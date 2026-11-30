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
 * members.remove: owners only. The last owner cannot be removed. The member's claims stay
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
            if ($member->isOwner() && $list->owners()->lockForUpdate()->count() <= 1) {
                throw ValidationException::withMessages(['member' => 'A list needs at least one owner.']);
            }
            $member->removed_at = now();
            $member->save();
            ListEvent::record(ListEventType::MemberRemoved, $list->id, $actor, memberId: $member->id);
        });

        MemberRemoved::dispatch($member, $actor);

        return ['id' => $member->id, 'removed' => true];
    }
}
