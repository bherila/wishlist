<?php

namespace App\Domain\Lists\DuplicateCheck;

use App\Domain\Lists\GiftMatches;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MatchSource;
use App\Jobs\CheckItemAgainstGifts;
use App\Models\Gift;
use App\Models\Item;
use App\Models\User;
use App\Models\UserAiKey;
use Bherila\GenAiLaravel\Clients\GenAiClientFactory;
use Bherila\GenAiLaravel\Contracts\GenAiClient;
use Bherila\GenAiLaravel\Contracts\QueuedGenAiClient;
use Bherila\GenAiLaravel\Credentials\AnthropicCredentials;
use Bherila\GenAiLaravel\Credentials\BedrockCredentials;
use Bherila\GenAiLaravel\Credentials\GeminiCredentials;
use Bherila\GenAiLaravel\Exceptions\GenAiRateLimitException;
use Bherila\GenAiLaravel\GenAiRequest;
use Bherila\GenAiLaravel\Mcp\EnqueueOptions;
use Bherila\GenAiLaravel\Mcp\McpClientFactory;
use Bherila\GenAiLaravel\Mcp\Models\McpMailbox;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Is the item an owner just added or edited one of the other gifts a guest already got? For each
 * guest with gifts on the list, one question about the item and that guest's gifts, answered by
 * the deployment's key while under budget, else the guest's own key, else the guest's own AI
 * client through their GenAI mailbox (config/duplicate_check.php). A yes becomes a pending
 * gift match the giver links or dismisses. Owners see none of it.
 */
final class DuplicateCheck
{
    public const string MAILBOX = 'wishlist-duplicate-check';

    public const string QUEUE = 'duplicate-check';

    /** Gifts asked about in one question. */
    public const int BATCH = 50;

    /** Most of one giver's gifts checked against one item: their oldest, in batches. */
    public const int MAX_GIFTS_PER_GIVER = 500;

    public function __construct(private readonly AiSpendLedger $ledger, private readonly McpClientFactory $mailboxes) {}

    /** After an owner adds or edits an item. A burst of edits is checked once. */
    public static function queue(Item $item): void
    {
        if ($item->amount_paid_cents !== null || ! (bool) config('duplicate_check.enabled', false)) {
            return;
        }
        CheckItemAgainstGifts::dispatch($item->id)
            ->delay(now()->addMinutes(max(0, (int) config('duplicate_check.delay_minutes', 1))))
            ->afterCommit();
    }

    public function run(Item $item): void
    {
        $list = $item->list;
        if ($item->amount_paid_cents !== null || $list->isArchived()) {
            return;
        }
        $givers = User::query()->whereIn('id', $this->openGifts($item)->select('user_id'))->orderBy('id')->get();
        foreach ($givers as $giver) {
            if (! ListViewer::for($giver, $list)->isGuest()) {
                continue;
            }
            $gifts = $this->openGifts($item)->where('user_id', $giver->id)
                ->orderBy('created_at')->orderBy('id')->limit(self::MAX_GIFTS_PER_GIVER)->get();
            foreach ($gifts->chunk(self::BATCH) as $batch) {
                $this->check($item, $giver, $batch->values());
            }
        }
    }

    /**
     * What the question says about the item. An answer to an older description is dropped:
     * the owner's edit queued a new question (UpdateItem).
     */
    public static function fingerprint(Item $item): string
    {
        return hash('sha256', json_encode(self::description($item), JSON_THROW_ON_ERROR));
    }

    /**
     * The item fields the question carries (DuplicateCheckPrompt).
     *
     * @return list<mixed>
     */
    private static function description(Item $item): array
    {
        return [$item->name, $item->notes, $item->url, $item->options];
    }

    /**
     * A completed answer, from any backend: re-check that the giver may still see the item and
     * that each gift is still theirs, then propose the matches.
     *
     * @param  array<string, string|null>  $matches  gift id => reason
     */
    public function apply(Item $item, User $giver, array $matches): int
    {
        if ($item->amount_paid_cents !== null || $matches === [] || ! ListViewer::for($giver, $item->list)->isGuest()) {
            return 0;
        }
        $gifts = Gift::query()->where('list_id', $item->list_id)->where('user_id', $giver->id)->whereKey(array_keys($matches))->get();

        return DB::transaction(function () use ($gifts, $item, $matches): int {
            foreach ($gifts as $gift) {
                GiftMatches::propose($gift, $item, MatchSource::Check, $matches[$gift->id] ?? null, null);
            }

            return $gifts->count();
        });
    }

    /**
     * Gifts on the item's list never yet paired with it, proposed or dismissed.
     *
     * @return Builder<Gift>
     */
    private function openGifts(Item $item): Builder
    {
        return Gift::query()
            ->where('list_id', $item->list_id)
            // Do not spend another guest's personal AI budget until they adopt the gift.
            ->where(fn ($query) => $query->whereNull('recorded_by')->orWhereNotNull('confirmed_at'))
            ->whereDoesntHave('matches', fn ($matches) => $matches->where('item_id', $item->id));
    }

    /** @param  Collection<int, Gift>  $gifts */
    private function check(Item $item, User $giver, Collection $gifts): void
    {
        $ids = array_values(array_map(strval(...), $gifts->pluck('id')->all()));
        $fingerprint = hash('sha256', json_encode([...self::description($item), $ids], JSON_THROW_ON_ERROR));
        $call = $this->ask($giver, fn ($client) => DuplicateCheckPrompt::request($client, $item, $gifts),
            'duplicate-check:'.$item->id.':'.$giver->id.':'.substr($fingerprint, 0, 32), [
                'wishlist_item_id' => $item->id,
                'wishlist_gift_ids' => $ids,
                'wishlist_item_fingerprint' => self::fingerprint($item),
            ]);
        if ($call !== null) {
            $this->apply($item, $giver, DuplicateCheckPrompt::matches($call, $ids));
        }
    }

    /**
     * @param  Closure(GenAiClient|QueuedGenAiClient): GenAiRequest  $build
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>|null
     */
    public function ask(User $giver, Closure $build, string $key, array $metadata): ?array
    {
        foreach ($this->clients($giver) as $source => $client) {
            try {
                $response = $build($client())->generate();
            } catch (GenAiRateLimitException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                // A bad, revoked or undecryptable key, a retired model: try the next backend.
                Log::warning('Duplicate check backend failed; trying the next one.', ['backend' => $source, 'exception' => $exception::class]);

                continue;
            }
            if ($source === 'deployment') {
                $this->ledger->record($response->usage);
            }

            return $response->toolCallByName(DuplicateCheckPrompt::TOOL);
        }

        if (! (bool) config('duplicate_check.mailbox', false) || ! (bool) config('genai.mcp.enabled', false)) {
            return null;
        }
        $mailbox = McpMailbox::query()->firstOrCreate(
            ['owner_type' => User::class, 'owner_id' => (string) $giver->id, 'name' => self::MAILBOX],
            ['enabled' => true],
        );
        if (! $mailbox->enabled) {
            return null;
        }
        $build($this->mailboxes->forMailbox($mailbox))->enqueue(new EnqueueOptions(
            queue: self::QUEUE,
            idempotencyKey: $key,
            expiresAt: now()->addDays(14),
            metadata: ['wishlist_user_id' => $giver->id, ...$metadata],
        ));

        return null;
    }

    /**
     * The model backends to try, in order. Each is built inside check()'s per-backend error
     * handling: reading a personal key decrypts it, which fails after an APP_KEY rotation.
     *
     * @return iterable<string, Closure(): GenAiClient>
     */
    private function clients(User $giver): iterable
    {
        $provider = config('duplicate_check.provider');
        if (is_string($provider) && $provider !== '' && filled(config("genai.providers.{$provider}.api_key")) && $this->ledger->underBudget()) {
            yield 'deployment' => fn (): GenAiClient => GenAiClientFactory::make($provider);
        }
        $key = UserAiKey::query()->find($giver->id);
        if ($key instanceof UserAiKey) {
            yield 'personal' => fn (): GenAiClient => GenAiClientFactory::make(credentials: match ($key->provider) {
                'gemini' => new GeminiCredentials($key->api_key, $key->model),
                'bedrock' => new BedrockCredentials($key->api_key, $key->region, model: $key->model),
                default => new AnthropicCredentials($key->api_key, $key->model),
            });
        }
    }
}
