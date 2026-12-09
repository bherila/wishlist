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
use Bherila\GenAiLaravel\Credentials\AnthropicCredentials;
use Bherila\GenAiLaravel\Credentials\BedrockCredentials;
use Bherila\GenAiLaravel\Credentials\GeminiCredentials;
use Bherila\GenAiLaravel\Exceptions\GenAiRateLimitException;
use Bherila\GenAiLaravel\Mcp\EnqueueOptions;
use Bherila\GenAiLaravel\Mcp\McpClientFactory;
use Bherila\GenAiLaravel\Mcp\Models\McpMailbox;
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

    public function __construct(private readonly AiSpendLedger $ledger, private readonly McpClientFactory $mailboxes) {}

    /** After an owner adds or edits an item. A burst of edits is checked once. */
    public static function queue(Item $item): void
    {
        if (! (bool) config('duplicate_check.enabled', false)) {
            return;
        }
        CheckItemAgainstGifts::dispatch($item->id)
            ->delay(now()->addMinutes(max(0, (int) config('duplicate_check.delay_minutes', 1))))
            ->afterCommit();
    }

    public function run(Item $item): void
    {
        $list = $item->list;
        if ($list->isArchived()) {
            return;
        }
        foreach ($this->openGifts($item)->groupBy('user_id') as $gifts) {
            $giver = $gifts->first()?->user;
            if ($giver instanceof User && ListViewer::for($giver, $list)->isGuest()) {
                $this->check($item, $giver, $gifts->values());
            }
        }
    }

    /**
     * A completed answer, from any backend: re-check that the giver may still see the item and
     * that each gift is still theirs, then propose the matches.
     *
     * @param  array<string, string|null>  $matches  gift id => reason
     */
    public function apply(Item $item, User $giver, array $matches): int
    {
        if ($matches === [] || ! ListViewer::for($giver, $item->list)->isGuest()) {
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
     * @return Collection<int, Gift>
     */
    private function openGifts(Item $item): Collection
    {
        return Gift::query()
            ->with('user')
            ->where('list_id', $item->list_id)
            ->whereDoesntHave('matches', fn ($matches) => $matches->where('item_id', $item->id))
            ->orderBy('created_at')->orderBy('id')
            ->limit(200)
            ->get();
    }

    /** @param  Collection<int, Gift>  $gifts */
    private function check(Item $item, User $giver, Collection $gifts): void
    {
        $ids = array_values(array_map(strval(...), $gifts->pluck('id')->all()));
        foreach ($this->clients($giver) as $source => $client) {
            try {
                $response = DuplicateCheckPrompt::request($client, $item, $gifts)->generate();
            } catch (GenAiRateLimitException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                // A bad or revoked key, a retired model: try the next backend.
                Log::warning('Duplicate check backend failed; trying the next one.', ['backend' => $source, 'exception' => $exception::class]);

                continue;
            }
            if ($source === 'deployment') {
                $this->ledger->record($response->usage);
            }
            $this->apply($item, $giver, DuplicateCheckPrompt::matches($response->toolCallByName(DuplicateCheckPrompt::TOOL), $ids));

            return;
        }

        $this->enqueue($item, $giver, $gifts);
    }

    /**
     * The model backends to try, in order.
     *
     * @return iterable<string, GenAiClient>
     */
    private function clients(User $giver): iterable
    {
        $provider = config('duplicate_check.provider');
        if (is_string($provider) && $provider !== '' && filled(config("genai.providers.{$provider}.api_key")) && $this->ledger->underBudget()) {
            yield 'deployment' => GenAiClientFactory::make($provider);
        }
        $key = UserAiKey::query()->find($giver->id);
        if ($key instanceof UserAiKey) {
            yield 'personal' => GenAiClientFactory::make(credentials: match ($key->provider) {
                'gemini' => new GeminiCredentials($key->api_key, $key->model),
                'bedrock' => new BedrockCredentials($key->api_key, $key->region, model: $key->model),
                default => new AnthropicCredentials($key->api_key, $key->model),
            });
        }
    }

    /**
     * Neither key: leave the question in the giver's own mailbox for an AI client they connect.
     *
     * @param  Collection<int, Gift>  $gifts
     */
    private function enqueue(Item $item, User $giver, Collection $gifts): void
    {
        if (! (bool) config('duplicate_check.mailbox', false) || ! (bool) config('genai.mcp.enabled', false)) {
            return;
        }
        $mailbox = McpMailbox::query()->firstOrCreate(
            ['owner_type' => User::class, 'owner_id' => (string) $giver->id, 'name' => self::MAILBOX],
            ['enabled' => true],
        );
        if (! $mailbox->enabled) {
            return;
        }
        $fingerprint = hash('sha256', json_encode([$item->name, $item->notes, $item->url, $gifts->pluck('id')->all()], JSON_THROW_ON_ERROR));

        DuplicateCheckPrompt::request($this->mailboxes->forMailbox($mailbox), $item, $gifts)->enqueue(new EnqueueOptions(
            queue: self::QUEUE,
            idempotencyKey: 'duplicate-check:'.$item->id.':'.$giver->id.':'.substr($fingerprint, 0, 32),
            expiresAt: now()->addDays(14),
            metadata: ['wishlist_item_id' => $item->id, 'wishlist_user_id' => $giver->id, 'wishlist_gift_ids' => $gifts->pluck('id')->values()->all()],
        ));
    }
}
