<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\Emails;
use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\InvitationLimits;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\Projections\Projections;
use App\Models\ListEvent;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * members.invite: owners only, rate limited per inviter and per list per day. Records the
 * member (bound at once when the address belongs to an account here, pending otherwise) and
 * fires InvitationRequested; sending the email and the provider invitation is a listener's job.
 * Re-inviting a removed member restores the row. Returns the member projection.
 */
final class InviteMember
{
    /**
     * @param  array<string, mixed>  $input  email, role? (guest|owner), note?
     * @return array<string, mixed>
     */
    public function handle(User $actor, WishList $list, array $input): array
    {
        $viewer = ListViewer::for($actor, $list)->mustOwn();
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = Emails::normalize($input['email']);
        }
        $data = Validator::make($input, [
            'email' => 'required|string|email|max:254',
            'role' => 'sometimes|string|in:'.MemberRole::Guest->value.','.MemberRole::Owner->value,
            'note' => 'sometimes|nullable|string|max:1000',
        ])->validate();

        $email = Emails::normalize((string) $data['email']);
        $role = MemberRole::from((string) ($data['role'] ?? MemberRole::Guest->value));

        $existing = ListMember::query()->where('list_id', $list->id)->where('email', $email)->first();
        if ($existing !== null && $existing->removed_at === null) {
            throw ValidationException::withMessages(['email' => 'That person is already on this list.']);
        }
        $account = User::query()->whereRaw('lower(email) = ?', [$email])->whereNotNull('oauth_subject')->first();
        if ($account !== null && $list->activeMembers()->where('user_id', $account->id)->exists()) {
            throw ValidationException::withMessages(['email' => 'That person is already on this list.']);
        }

        InvitationLimits::hit($actor, $list);

        $member = DB::transaction(function () use ($actor, $list, $email, $role, $existing, $account): ListMember {
            $member = $existing ?? new ListMember(['list_id' => $list->id, 'email' => $email]);
            $member->fill([
                'user_id' => $account?->id,
                'role' => $role,
                'invited_by_id' => $actor->id,
                'invited_at' => now(),
                'joined_at' => null,
                'removed_at' => null,
            ])->save();
            ListEvent::record(ListEventType::MemberInvited, $list->id, $actor, memberId: $member->id, data: ['role' => $role->value]);

            return $member;
        });

        InvitationRequested::dispatch($member, $list, $actor, false, isset($data['note']) ? (string) $data['note'] : null);

        return Projections::for($viewer)->member($member->load('user'));
    }
}
