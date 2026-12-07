<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\OwnerContinuity;
use App\Domain\Lists\Projections\Projections;
use App\Models\Claim;
use App\Models\ListEvent;
use App\Models\ListMember;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * members.update: owners only. Makes a member a co-owner or a guest.
 *
 * - **To guest:** the list keeps an owner who can sign in (OwnerContinuity).
 * - **To owner:** refused while they hold claims on the list. An owner never sees claims, so
 *   promoting a claimer would hide their own gifts from them and leave an owner holding claims;
 *   they release them first.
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
            } elseif ($member->user_id !== null) {
                $claims = Claim::query()->where('user_id', $member->user_id)
                    ->whereHas('item', fn ($items) => $items->where('list_id', $member->list_id))->count();
                if ($claims > 0) {
                    throw ValidationException::withMessages(['role' => sprintf(
                        'They have %d %s on this list. Owners never see claims, so release them before making them an owner.',
                        $claims, $claims === 1 ? 'claim' : 'claims',
                    )]);
                }
            }

            $from = $member->role;
            $member->role = $role;
            $member->save();
            ListEvent::record(ListEventType::MemberRoleChanged, $member->list_id, $actor, memberId: $member->id, data: ['from' => $from->value, 'to' => $role->value]);
        });

        return Projections::for($viewer)->member($member->refresh()->load('user'));
    }
}
