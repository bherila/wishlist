<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Models\Item;
use App\Models\ItemFollower;
use App\Models\User;

/**
 * "Email me new messages": follow (unmuted) or mute an item. Any member. Muting stops email and
 * push for that item. Returns only the caller's own follow state.
 */
final class SetItemMuted
{
    /** @return array{item_id: string, following: bool} */
    public function handle(User $actor, Item $item, bool $muted): array
    {
        ListViewer::forItem($actor, $item)->mustSee();

        $follower = ItemFollower::query()->firstOrNew(['item_id' => $item->id, 'user_id' => $actor->id]);
        $follower->muted_at = $muted ? ($follower->muted_at ?? now()) : null;
        $follower->save();

        return ['item_id' => $item->id, 'following' => ! $muted];
    }
}
