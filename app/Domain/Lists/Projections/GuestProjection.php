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
        $items = $this->loadItems();
        $available = 0;
        $mine = 0;
        foreach ($items as $item) {
            $claims = $this->claimsOf($item);
            if ($claims->sum('quantity') < $item->quantity) {
                $available++;
            }
            if ($claims->contains('user_id', $this->viewer->user->id)) {
                $mine++;
            }
        }

        return parent::card() + [
            'available_item_count' => $available,
            'my_claimed_item_count' => $mine,
        ];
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
            'available_quantity' => max(0, $item->quantity - $claimed),
            'my_claim_quantity' => $myClaim->quantity ?? 0,
            'claims' => $claims->map(fn (Claim $claim): array => [
                'user' => ['id' => $claim->user_id, 'name' => $claim->user->name],
                'quantity' => $claim->quantity,
                'mine' => $claim->user_id === $this->viewer->user->id,
                'created_at' => $claim->created_at->toJSON(),
            ])->values()->all(),
            'messages_count' => [
                MessageAudience::Guests->value => $this->countMessages($item, MessageAudience::Guests),
                MessageAudience::Everyone->value => $this->countMessages($item, MessageAudience::Everyone),
            ],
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
