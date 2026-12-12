<?php

namespace App\Domain\Lists\Projections;

use App\Domain\Lists\Invitations\ProviderInvitationStatus;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\Validation\AlreadyHaveRules;
use App\Domain\Lists\Validation\ItemRules;
use App\Models\AlreadyHave;
use App\Models\Item;
use App\Models\ItemMessage;
use App\Models\ListMember;
use App\Models\WishList;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The owner-side projection, and the base every other projection extends. Everything here is
 * safe for an owner: list and item fields, `everyone`-audience messages, members. Nothing here
 * may read claims, followers, list_events or `guests`-audience messages; the owner-blind census
 * test (tests/Feature/Privacy) holds it to that.
 */
class OwnerProjection implements ListProjection
{
    public function __construct(protected readonly ListViewer $viewer) {}

    public function wishList(): WishList
    {
        return $this->viewer->list;
    }

    public function list(): array
    {
        $list = $this->viewer->list;
        $items = $this->loadItems();

        return $this->listFields($list) + $this->listExtras() + [
            'items' => $items->map(fn (Item $item): array => $this->item($item))->values()->all(),
            'already_have' => $list->alreadyHave()->orderBy('created_at')->orderBy('id')->limit(AlreadyHaveRules::MAX_PER_LIST)->get()
                ->map(fn (AlreadyHave $entry): array => self::alreadyHave($entry))->values()->all(),
        ];
    }

    /**
     * Something the owners already have. Owner-written and claim-free, so every role sees the
     * same fields.
     *
     * @return array<string, mixed>
     */
    public static function alreadyHave(AlreadyHave $entry): array
    {
        return [
            'id' => $entry->id,
            'name' => $entry->name,
            'url' => $entry->url,
            'notes' => $entry->notes,
            'created_at' => $entry->created_at->toJSON(),
        ];
    }

    public function card(): array
    {
        return $this->listFields($this->viewer->list);
    }

    public function item(Item $item): array
    {
        return [
            'id' => $item->id,
            'list_id' => $item->list_id,
            'name' => $item->name,
            'url' => $item->url,
            'price_estimate_cents' => $item->price_estimate_cents,
            'self_purchased' => $item->amount_paid_cents !== null,
            'amount_paid_cents' => $item->amount_paid_cents,
            'purchase_notes' => $item->purchase_notes,
            'currency' => $item->currency,
            'notes' => $item->notes,
            'specs' => ItemRules::present($item->specs),
            'options' => ItemRules::presentOptions($item->options),
            'priority' => $item->priority,
            'substitutes' => $item->substitutes,
            'quantity' => $item->quantity,
            'position' => $item->position,
            'created_at' => $item->created_at->toJSON(),
            'updated_at' => $item->updated_at->toJSON(),
            // Only `everyone`-audience messages: never count the guests lane here.
            'question_count' => $this->countMessages($item, MessageAudience::Everyone),
        ];
    }

    public function messages(Item $item, ?string $before = null, int $limit = self::MESSAGE_PAGE): array
    {
        $limit = max(1, min($limit, self::MESSAGE_PAGE));
        $audiences = array_map(fn (MessageAudience $a): string => $a->value, $this->viewer->readableAudiences());
        $query = $item->messages()->whereIn('audience', $audiences)->with('author');

        if ($before !== null) {
            // The cursor must be a message this viewer may read on this item; any other id is
            // refused the same way, so a cursor never confirms a message outside the audiences.
            $cursor = $item->messages()->whereIn('audience', $audiences)->whereKey($before)->first(['id', 'created_at']);
            if ($cursor === null) {
                throw ValidationException::withMessages(['before' => 'That cursor is not part of this conversation.']);
            }
            $query->where(fn ($q) => $q
                ->where('created_at', '<', $cursor->created_at)
                ->orWhere(fn ($q) => $q->where('created_at', $cursor->created_at)->where('id', '<', $cursor->id)));
        }

        // Newest first to take the window, then oldest first for the reader.
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get();
        $page = $rows->take($limit)->reverse()->values();

        return [
            'messages' => $page->map(fn (ItemMessage $message): array => $this->message($message))->all(),
            'next_cursor' => $rows->count() > $limit ? $page->first()?->id : null,
        ];
    }

    public function message(ItemMessage $message): array
    {
        if (! $this->viewer->canRead($message->audience)) {
            throw new \LogicException('A message outside the viewer\'s audiences must not be projected.');
        }

        $author = $message->author;

        return [
            'id' => $message->id,
            'item_id' => $message->item_id,
            'audience' => $message->audience->value,
            'body' => $message->body,
            'source' => $message->source->value,
            'via_email' => $message->source->value === 'email',
            'is_system' => $message->author_id === null,
            'author' => $author === null ? null : ['id' => $author->id, 'name' => $author->name],
            'mine' => $message->author_id !== null && $message->author_id === $this->viewer->user->id,
            'created_at' => $message->created_at->toJSON(),
        ];
    }

    public function members(): array
    {
        return $this->viewer->list->activeMembers()
            ->with('user')
            ->orderByRaw("case when role = 'owner' then 0 else 1 end")
            ->orderBy('id')
            ->limit(1000)
            ->get()
            ->map(fn (ListMember $member): array => $this->member($member))
            ->values()
            ->all();
    }

    public function member(ListMember $member): array
    {
        return [
            'id' => $member->id,
            'user_id' => $member->user_id,
            'name' => $member->user?->name,
            'email' => $this->viewer->isOwner() || $member->user_id === $this->viewer->user->id ? $member->email : null,
            'role' => $member->role->value,
            'status' => $this->memberStatus($member),
            'invited_at' => $member->invited_at?->toJSON(),
            'joined_at' => $member->joined_at?->toJSON(),
        ];
    }

    /**
     * The member's status; owners also see `retrying` for a pending invitation the identity
     * provider has not taken yet (it was unavailable or busy, and the queue tries again).
     */
    private function memberStatus(ListMember $member): string
    {
        $status = $member->status();

        return $status === 'pending_signup' && $this->viewer->isOwner()
            && $member->provider_invitation_status === ProviderInvitationStatus::Retrying ? 'retrying' : $status;
    }

    /**
     * The fields shared by the list and the dashboard card (ListBase in the UI's types).
     *
     * @return array<string, mixed>
     */
    protected function listFields(WishList $list): array
    {
        return [
            'role' => $this->viewer->role->value,
            'id' => $list->id,
            'title' => $list->title,
            'occasion' => $list->occasion->value,
            'event_date' => $list->event_date?->toDateString(),
            'description' => $list->description,
            'linked_url' => $list->linked_url,
            'archived_at' => $list->archived_at?->toJSON(),
            'created_at' => $list->created_at->toJSON(),
            'updated_at' => $list->updated_at->toJSON(),
            'owners' => $this->owners(),
            'item_count' => self::preloaded($list, 'items_count') ?? $list->items()->count(),
            // The people the list is shared with: active guest members, joined or not.
            'member_count' => self::preloaded($list, 'guest_members_count') ?? $list->activeMembers()->where('role', MemberRole::Guest->value)->count(),
        ];
    }

    /**
     * Load what listFields() reads for many lists at once (Projections::dashboard): item and
     * guest counts as aggregates, and the owners with their accounts. Nothing claim-side.
     *
     * @param  EloquentCollection<int, WishList>  $lists
     */
    public static function preloadCards(EloquentCollection $lists): void
    {
        $lists->loadCount([
            'items',
            'activeMembers as guest_members_count' => fn ($q) => $q->where('role', MemberRole::Guest->value),
        ]);
        $lists->load(['owners' => fn ($q) => $q->with('user')->orderBy('id')]);
    }

    /** An aggregate loaded onto the model, or null when it was not. */
    protected static function preloaded(WishList $list, string $attribute): ?int
    {
        $attributes = $list->getAttributes();

        return array_key_exists($attribute, $attributes) ? (int) $attributes[$attribute] : null;
    }

    /**
     * Fields only the full list carries, by role.
     *
     * @return array<string, mixed>
     */
    protected function listExtras(): array
    {
        return [
            'member_id' => $this->viewer->member?->id,
            'pending_member_count' => $this->viewer->list->activeMembers()->whereNull('joined_at')->count(),
        ];
    }

    /** @return array<int, array{id: int|null, name: string|null}> */
    protected function owners(): array
    {
        $list = $this->viewer->list;
        $owners = $list->relationLoaded('owners')
            ? $list->owners
            : $list->owners()->with('user')->orderBy('id')->get();

        return $owners
            ->map(fn (ListMember $m): array => ['id' => $m->user_id, 'name' => $m->user?->name])
            ->values()
            ->all();
    }

    /** @return Collection<int, Item> */
    protected function loadItems(): Collection
    {
        $query = $this->viewer->list->items();
        foreach ($this->viewer->readableAudiences() as $audience) {
            $query->withCount(['messages as '.$audience->value.'_messages_count' => fn ($q) => $q->where('audience', $audience->value)]);
        }

        return $this->eagerLoad($query)
            ->orderBy('position')
            ->orderBy('created_at')
            ->limit(2000)
            ->get();
    }

    /**
     * @param  HasMany<Item, WishList>  $query
     * @return HasMany<Item, WishList>
     */
    protected function eagerLoad(HasMany $query): HasMany
    {
        return $query;
    }

    protected function countMessages(Item $item, MessageAudience $audience): int
    {
        $preloaded = $item->getAttribute($audience->value.'_messages_count');
        if ($preloaded !== null) {
            return (int) $preloaded;
        }

        return $item->messages()->where('audience', $audience->value)->count();
    }
}
