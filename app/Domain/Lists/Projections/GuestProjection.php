<?php

namespace App\Domain\Lists\Projections;

use App\Domain\Lists\MessageAudience;
use App\Models\Claim;
use App\Models\Item;
use App\Models\ItemFollower;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The guest projection: everything the owner projection has, plus claims (with claimer names),
 * availability, guests-audience messages and the viewer's follow state.
 */
final class GuestProjection extends OwnerProjection
{
    public function card(): array
    {
        return parent::card() + $this->unitCounts();
    }

    public function list(): array
    {
        return parent::list() + $this->unitCounts();
    }

    protected function listExtras(): array
    {
        return ['member_id' => $this->viewer->member?->id];
    }

    /**
     * Units across the list: still available, wanted in total, claimed by the viewer.
     *
     * @return array{available_count: int, total_quantity: int, my_claim_count: int}
     */
    private function unitCounts(): array
    {
        $available = 0;
        $total = 0;
        $mine = 0;
        foreach ($this->loadItems() as $item) {
            $claims = $this->claimsOf($item);
            $total += $item->quantity;
            $available += max(0, $item->quantity - (int) $claims->sum('quantity'));
            $mine += (int) $claims->where('user_id', $this->viewer->user->id)->sum('quantity');
        }

        return ['available_count' => $available, 'total_quantity' => $total, 'my_claim_count' => $mine];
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
            'claims' => $claims->map(fn (Claim $claim): array => [
                'user' => ['id' => $claim->user_id, 'name' => $claim->user->name],
                'quantity' => $claim->quantity,
                'mine' => $claim->user_id === $this->viewer->user->id,
                'created_at' => $claim->created_at->toJSON(),
            ])->values()->all(),
            'message_count' => $this->countMessages($item, MessageAudience::Guests) + $this->countMessages($item, MessageAudience::Everyone),
            'following' => $follow !== null && $follow->muted_at === null,
        ];
    }

    protected function eagerLoad(HasMany $query): HasMany
    {
        return $query->with([
            'claims' => fn ($q) => $q->with('user')->orderBy('created_at')->orderBy('id'),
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

        $claims = $item->claims()->with('user')->orderBy('created_at')->orderBy('id')->get();
        $item->setRelation('claims', $claims);

        return $claims;
    }
}
