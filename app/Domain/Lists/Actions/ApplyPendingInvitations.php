<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\Emails;
use App\Domain\Lists\ListEventType;
use App\Models\ListEvent;
use App\Models\ListMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Bind pending invitations (no account yet) whose normalised address matches the address the
 * identity provider has just verified for this user. Run from OAuthLoginController::afterSignIn().
 * A pending row on a list the user is already on is superseded (marked removed).
 * Returns how many invitations were applied. Internal: not an API operation.
 */
final class ApplyPendingInvitations
{
    public function handle(User $user, string $verifiedEmail): int
    {
        $email = Emails::normalize($verifiedEmail);
        if ($email === '') {
            return 0;
        }

        return DB::transaction(function () use ($user, $email): int {
            $pending = ListMember::query()
                ->where('email', $email)
                ->whereNull('user_id')
                ->whereNull('removed_at')
                ->lockForUpdate()
                ->get();

            $applied = 0;
            foreach ($pending as $member) {
                $alreadyOn = ListMember::query()
                    ->where('list_id', $member->list_id)
                    ->where('user_id', $user->id)
                    ->whereNull('removed_at')
                    ->exists();
                if ($alreadyOn) {
                    $member->removed_at = now();
                    $member->provider_invitation_link = null;
                    $member->save();

                    continue;
                }

                $member->user_id = $user->id;
                $member->joined_at = now();
                // The provider's acceptance link is spent; keep no copy of the credential.
                $member->provider_invitation_link = null;
                $member->save();
                ListEvent::record(ListEventType::MemberJoined, $member->list_id, $user, memberId: $member->id);
                $applied++;
            }

            return $applied;
        });
    }
}
