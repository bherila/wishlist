<?php

namespace App\Listeners\Lists;

use App\Domain\Lists\Events\MemberRemoved;
use App\Models\ListMember;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationUnavailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Removing a pending member (no account yet) revokes their invitation at the identity provider,
 * so the sign-up link stops admitting them, and drops the stored copy of the link.
 *
 * It is keyed to the member row and the invitation the removal ended: if the row was restored by
 * a re-invitation before this ran (a queued retry during a provider outage), it does nothing, and
 * a removal's stale revoke never touches a newer invitation or its link.
 *
 * The provider's invitation admits the address, not a list, and the address can be pending on
 * other lists too (SendInvitation shares one invitation between them). While it is, the
 * invitation stays: revoking it would end theirs as well.
 */
final class RevokeProviderInvitation implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = SendInvitation::ATTEMPTS;

    public function __construct(private readonly ApplicationInvitations $invitations) {}

    public function handle(MemberRemoved $event): void
    {
        $member = ListMember::query()->find($event->member->id);
        if ($member === null || $member->removed_at === null || $member->user_id !== null) {
            return;
        }
        // None at removal: an invitation still being created (the provider was busy) may have
        // landed on the row since. The row is still removed, so that one is ended too.
        $invitationId = $event->providerInvitationId ?? $member->provider_invitation_id;
        if ($invitationId === null) {
            return;
        }
        if ($member->provider_invitation_id === $invitationId) {
            $member->forceFill(['provider_invitation_link' => null])->save();
        }

        if (SendInvitation::pendingRowsOf($member->email)->whereKeyNot($member->id)->exists()) {
            return;
        }

        $actor = $event->remover->oauth_subject;
        if ($actor === null) {
            return;
        }

        try {
            $this->invitations->revoke($actor, $invitationId);
        } catch (ApplicationInvitationNotFound|ApplicationInvitationConflict) {
            // Already gone, or accepted (then sign-in binds nothing: the row is removed).
        } catch (ApplicationInvitationUnavailable|ApplicationInvitationRateLimited $busy) {
            if ($this->attempts() < $this->tries) {
                $this->release($busy->retryAfter ?? SendInvitation::BACKOFF[min($this->attempts(), count(SendInvitation::BACKOFF)) - 1]);
            }
        } catch (ApplicationInvitationException|InvalidArgumentException $refused) {
            Log::warning('invitations: revoke refused', ['member_id' => $member->id, 'error' => $refused instanceof ApplicationInvitationException ? $refused->error->value : 'invalid_argument']);
        }
    }
}
