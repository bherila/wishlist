<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\Events\MemberRemoved;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Models\ListEvent;
use App\Models\ListMember;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * members.remove: owners only. The last active owner bound to an account cannot be removed. The member's claims stay
 * (they may already have bought the gift); MemberRemoved lets the mail stream rotate their
 * reply tokens.
 */
final class RemoveMember
{
    /** @return array{id: int, removed: true} */
    public function handle(User $actor, ListMember $member): array
    {
        $list = $member->list;
        ListViewer::for($actor, $list)->mustOwn();
        if ($member->removed_at !== null) {
            throw (new ModelNotFoundException)->setModel(ListMember::class, [$member->id]);
        }

        DB::transaction(function () use ($actor, $list, $member): void {
            // Only another active owner bound to an account keeps the list owned: a pending
            // owner invitation cannot sign in to manage it. Removing a pending owner row never
            // takes away the list's last owner, so it is always allowed.
            if ($member->isOwner() && $member->user_id !== null) {
                $otherOwners = $list->owners()
                    ->whereNotNull('user_id')
                    ->whereKeyNot($member->id)
                    ->lockForUpdate()
                    ->count();
                if ($otherOwners === 0) {
                    throw ValidationException::withMessages(['member' => 'A list needs at least one owner.']);
                }
            }
            $member->removed_at = now();
            $member->save();
            ListEvent::record(ListEventType::MemberRemoved, $list->id, $actor, memberId: $member->id);
        });

        MemberRemoved::dispatch($member, $actor);

        return ['id' => $member->id, 'removed' => true];
    }
}
