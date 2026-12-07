<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\OwnerContinuity;
use App\Domain\Lists\Projections\Projections;
use App\Models\ListEvent;
use App\Models\ListMember;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * members.update: owners only. Makes a member a co-owner or a guest.
 *
 * - **To guest:** the list keeps an owner who can sign in (OwnerContinuity).
 * - **To owner:** always allowed. Whether the member holds claims never changes the answer, its
 *   wording or the response: any difference would tell the owner a guest has claimed something.
 *   Their claims stay, so guests still see those gifts as taken and nobody buys one twice; like
 *   every owner, they no longer see claims (their own included) until they are a guest again.
 *   Inviting someone as an owner, including a removed member with claims, behaves the same.
 *
 * Setting the role a member already has changes nothing and records nothing.
 */
final class ChangeMemberRole
{
    /**
     * @param  array<string, mixed>  $input  role (guest|owner)
     * @return array<string, mixed> the member projection
     */
    public function handle(User $actor, ListMember $member, array $input): array
    {
        $list = $member->list;
        $viewer = ListViewer::for($actor, $list)->mustOwn();
        if ($member->removed_at !== null) {
            throw (new ModelNotFoundException)->setModel(ListMember::class, [$member->id]);
        }
        $role = MemberRole::from((string) Validator::make($input, [
            'role' => 'required|string|in:'.MemberRole::Guest->value.','.MemberRole::Owner->value,
        ])->validate()['role']);

        DB::transaction(function () use ($actor, $member, $role): void {
            $member = ListMember::query()->lockForUpdate()->findOrFail($member->id);
            if ($member->role === $role) {
                return;
            }
            if ($role === MemberRole::Guest) {
                OwnerContinuity::assertNotLastOwner($member);
            }

            $from = $member->role;
            $member->role = $role;
            $member->save();
            ListEvent::record(ListEventType::MemberRoleChanged, $member->list_id, $actor, memberId: $member->id, data: ['from' => $from->value, 'to' => $role->value]);
        });

        return Projections::for($viewer)->member($member->refresh()->load('user'));
    }
}
