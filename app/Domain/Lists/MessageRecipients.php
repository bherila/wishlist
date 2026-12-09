<?php

namespace App\Domain\Lists;

use App\Models\ItemFollower;
use App\Models\ItemMessage;
use App\Models\ListMember;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who should hear about a message, computed at send time: the item's current followers who are
 * still active members allowed to read its audience, minus the author, muted followers and
 * disabled accounts (User::canLogin(), as the mail side's ListFollowerDirectory checks).
 * Owners never receive a `guests` message. Mail and push both use this.
 */
final class MessageRecipients
{
    /** @return Collection<int, User> */
    public static function for(ItemMessage $message): Collection
    {
        $item = $message->item;

        $followerIds = ItemFollower::query()
            ->where('item_id', $item->id)
            ->whereNull('muted_at')
            ->when($message->author_id !== null, fn ($q) => $q->where('user_id', '!=', $message->author_id))
            ->pluck('user_id');

        $roles = $message->audience === MessageAudience::Guests
            ? [MemberRole::Guest->value]
            : [MemberRole::Guest->value, MemberRole::Owner->value];

        $memberIds = ListMember::query()
            ->where('list_id', $item->list_id)
            ->whereNull('removed_at')
            ->whereIn('role', $roles)
            ->whereIn('user_id', $followerIds)
            ->pluck('user_id');

        // Someone with an owner row on the list is owner-side, whatever other row they have.
        $ownerIds = $message->audience === MessageAudience::Guests
            ? ListMember::query()->where('list_id', $item->list_id)->whereNull('removed_at')
                ->where('role', MemberRole::Owner->value)->whereNotNull('user_id')->pluck('user_id')
            : collect();

        return User::query()->whereIn('id', $memberIds)->whereNotIn('id', $ownerIds)->orderBy('id')->get()
            ->filter(fn (User $user): bool => $user->canLogin())
            ->values();
    }
}
