<?php

namespace App\Domain\Lists;

use App\Models\ListMember;
use Illuminate\Validation\ValidationException;

/**
 * A list always keeps an owner who can sign in to manage it. Removing a member or taking
 * away their owner role (RemoveMember, ChangeMemberRole) first asks this, inside the
 * transaction that makes the change.
 */
final class OwnerContinuity
{
    /**
     * Refuses when $member is the list's last active owner bound to an account. A pending
     * owner invitation cannot sign in, so it neither counts as another owner nor needs one.
     */
    public static function assertNotLastOwner(ListMember $member): void
    {
        if (! $member->isOwner() || $member->user_id === null) {
            return;
        }

        $otherOwners = $member->list->owners()
            ->whereNotNull('user_id')
            ->whereKeyNot($member->id)
            ->lockForUpdate()
            ->count();
        if ($otherOwners === 0) {
            throw ValidationException::withMessages(['member' => 'A list needs at least one owner.']);
        }
    }
}
