<?php

namespace App\Domain\Lists\Projections;

use App\Domain\Lists\DuplicateCheck\OwnedCheck;
use App\Domain\Lists\GuestRecording;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MessageAudience;
use App\Models\Claim;
use App\Models\Gift;
use App\Models\GiftMatch;
use App\Models\Item;
use App\Models\ItemFollower;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The guest projection: everything the owner projection has, plus claims (with claimer names),
 * availability, the other gifts guests recorded, guests-audience messages and the viewer's
 * follow state.
 */
final class GuestProjection extends OwnerProjection
{
    /** The relation unitCounts() reads: the list's items with claim totals only. */
    private const UNIT_ITEMS = 'unitCountItems';

    public function card(): array
    {
        return parent::card() + $this->unitCounts();
    }

    public function list(): array
    {
        return parent::list() + $this->unitCounts() + ['gifts' => $this->gifts(), 'gift_matches' => $this->matches()];
    }

    /**
     * The other gifts guests recorded for this list's owner (not on the list), oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function gifts(): array
    {
        $this->viewer->list->load('alreadyHave');

        return Gift::query()->with(['user', 'recorder'])->where('list_id', $this->viewer->list->id)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (Gift $gift): array => self::giftFor($this->viewer, $gift))->values()->all();
    }

    /**
     * Matches waiting for their giver: an item on the list that may be someone's other gift.
     *
     * @return array<int, array<string, mixed>>
     */
    private function matches(): array
    {
        return GiftMatch::query()->pending()
            ->whereHas('gift', fn ($gifts) => $gifts->where('list_id', $this->viewer->list->id))
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (GiftMatch $match): array => self::matchFor($match))->values()->all();
    }

    /** @return array<string, mixed> */
    public static function matchFor(GiftMatch $match): array
    {
        return [
            'id' => $match->id,
            'gift_id' => $match->gift_id,
            'item_id' => $match->item_id,
            'source' => $match->source->value,
            'reason' => $match->reason,
            'dismissed' => $match->dismissed_at !== null,
            'created_at' => $match->created_at->toJSON(),
        ];
    }

    /**
     * One gift as a guest of its list sees it. Callers have already established that the viewer
     * is a guest; an owner never reaches this.
     *
     * @return array<string, mixed>
     */
    public static function giftFor(ListViewer $viewer, Gift $gift): array
    {
        return [
            ...GuestRecording::present($viewer->user, $gift),
            'id' => $gift->id,
            'name' => $gift->name,
            'notes' => $gift->notes,
            'user' => ['id' => $gift->user_id, 'name' => $gift->user->name],
            ...($gift->user_id === $viewer->user->id ? OwnedCheck::warning($gift, $viewer->list) : []),
            'mine' => $gift->user_id === $viewer->user->id,
            'created_at' => $gift->created_at->toJSON(),
        ];
    }

    protected function listExtras(): array
    {
        return ['member_id' => $this->viewer->member?->id];
    }

    /**
     * Units across the list: still available, wanted in total, claimed by the viewer. An item
     * claimed past its quantity (the owner lowered it) counts as 0 available, never negative.
     *
     * @return array{available_count: int, total_quantity: int, my_claim_count: int}
     */
    private function unitCounts(): array
    {
        $list = $this->viewer->list;
        // Preloaded only by Projections::dashboard(); otherwise read fresh, never cached on
        // the model, so a later projection of the same list sees later claims.
        /** @var Collection<int, Item> $items */
        $items = $list->relationLoaded(self::UNIT_ITEMS)
            ? $list->getRelation(self::UNIT_ITEMS)
            : self::unitItems([$list->id], $this->viewer->user)->get($list->id) ?? new Collection;

        $available = 0;
        $total = 0;
        $mine = 0;
        foreach ($items as $item) {
            $total += $item->quantity;
            $available += max(0, $item->quantity - (int) $item->getAttribute('claimed_units'));
            $mine += (int) $item->getAttribute('my_claimed_units');
        }

        return ['available_count' => $available, 'total_quantity' => $total, 'my_claim_count' => $mine];
    }

    /**
     * Load each list's items with claim totals, for many lists in one query (the dashboard).
     *
     * @param  Collection<int, WishList>  $lists
     */
    public static function preloadUnitCounts(Collection $lists, User $viewer): void
    {
        if ($lists->isEmpty()) {
            return;
        }

        $items = self::unitItems($lists->modelKeys(), $viewer);
        foreach ($lists as $list) {
            $list->setRelation(self::UNIT_ITEMS, $items->get($list->id) ?? new Collection);
        }
    }

    /**
     * Items of the given lists with their claim totals, grouped by list id.
     *
     * @param  array<int, string>  $listIds
     * @return \Illuminate\Support\Collection<string, Collection<int, Item>>
     */
    private static function unitItems(array $listIds, User $viewer): \Illuminate\Support\Collection
    {
        /** @var \Illuminate\Support\Collection<string, Collection<int, Item>> */
        return Item::query()
            ->select(['id', 'list_id', 'quantity'])
            ->whereIn('list_id', $listIds)
            ->withSum('claims as claimed_units', 'quantity')
            ->withSum(['claims as my_claimed_units' => fn ($q) => $q->where('user_id', $viewer->id)], 'quantity')
            ->get()
            ->groupBy('list_id');
    }

    public function item(Item $item): array
    {
        $claims = $this->claimsOf($item);
        $claimed = (int) $claims->sum('quantity');
        $myClaim = $claims->firstWhere('user_id', $this->viewer->user->id);
        $follow = $item->relationLoaded('followers')
            ? $item->followers->first()
            : ItemFollower::query()->where('item_id', $item->id)->where('user_id', $this->viewer->user->id)->first();

        return parent::item($item) + [
            'claimed_quantity' => $claimed,
            'available' => max(0, $item->quantity - $claimed),
            'my_claim_quantity' => $myClaim->quantity ?? 0,
            'my_claim_reimbursed' => (bool) $myClaim?->reimbursed,
            'my_claim_done' => $myClaim?->done_at !== null,
            'claims' => $claims->map(fn (Claim $claim): array => [
                'user' => ['id' => $claim->user_id, 'name' => $claim->user->name],
                ...GuestRecording::present($this->viewer->user, $claim),
                'quantity' => $claim->quantity,
                'mine' => $claim->user_id === $this->viewer->user->id,
                'done' => $claim->done_at !== null,
                'created_at' => $claim->created_at->toJSON(),
            ])->values()->all(),
            'message_count' => $this->countMessages($item, MessageAudience::Guests) + $this->countMessages($item, MessageAudience::Everyone),
            'following' => $follow !== null && $follow->muted_at === null,
        ];
    }

    protected function eagerLoad(HasMany $query): HasMany
    {
        return $query->with([
            'claims' => fn ($q) => $q->with(['user', 'recorder'])->orderBy('created_at')->orderBy('id'),
            'followers' => fn ($q) => $q->where('user_id', $this->viewer->user->id),
        ]);
    }

    /** @return Collection<int, Claim> */
    private function claimsOf(Item $item): Collection
    {
        if ($item->relationLoaded('claims')) {
            /** @var Collection<int, Claim> */
            return $item->getRelation('claims');
        }

        $claims = $item->claims()->with(['user', 'recorder'])->orderBy('created_at')->orderBy('id')->get();
        $item->setRelation('claims', $claims);

        return $claims;
    }
}
