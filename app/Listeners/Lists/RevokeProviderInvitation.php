<?php

namespace App\Listeners\Lists;

use App\Domain\Lists\Events\MemberRemoved;
use App\Domain\Lists\Invitations\AddressInvitationLock;
use App\Models\ListMember;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationUnavailable;
use Illuminate\Contracts\Cache\LockTimeoutException;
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
 * invitation stays: revoking it would end theirs as well. That check and the revoke run under
 * the address's AddressInvitationLock, which SendInvitation holds for its whole issue.
 */
final class RevokeProviderInvitation implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = SendInvitation::ATTEMPTS;

    public function __construct(
        private readonly ApplicationInvitations $invitations,
        private readonly AddressInvitationLock $addressLock,
    ) {}

    public function handle(MemberRemoved $event): void
    {
        $member = ListMember::query()->find($event->member->id);
        if (! self::stillRemoved($member)) {
            return;
        }
        // None at removal: an invitation still being created (the provider was busy) may have
        // landed on the row since. The row is still removed, so that one is ended too.
        $invitationId = $event->providerInvitationId ?? $member->provider_invitation_id;
        if ($invitationId === null) {
            return;
        }

        try {
            // Everything from here runs under the address lock, so another list's (or this
            // row's own) re-invitation either finished first and is seen below, or waits until
            // the revoke has landed and then creates a new invitation.
            $this->addressLock->hold($member->email, function () use ($member, $event, $invitationId): void {
                // Re-read: the row may have been restored by a re-invitation while this waited.
                $member = ListMember::query()->find($member->id);
                if (! self::stillRemoved($member)) {
                    return;
                }
                if ($member->provider_invitation_id === $invitationId) {
                    $member->forceFill(['provider_invitation_link' => null])->save();
                }
                $actor = $event->remover->oauth_subject;
                if ($actor !== null && ! SendInvitation::pendingRowsOf($member->email)->whereKeyNot($member->id)->exists()) {
                    $this->revoke($member, $actor, $invitationId);
                }
            });
        } catch (LockTimeoutException) {
            if (! $this->retryLater(null)) {
                Log::warning('invitations: revoke gave up waiting for the address', ['member_id' => $member->id]);
            }
        }
    }

    /** @phpstan-assert-if-true ListMember $member */
    private static function stillRemoved(?ListMember $member): bool
    {
        return $member !== null && $member->removed_at !== null && $member->user_id === null;
    }

    private function revoke(ListMember $member, string $actor, int $invitationId): void
    {
        try {
            $this->invitations->revoke($actor, $invitationId);
        } catch (ApplicationInvitationNotFound|ApplicationInvitationConflict) {
            // Already gone, or accepted (then sign-in binds nothing: the row is removed).
        } catch (ApplicationInvitationUnavailable|ApplicationInvitationRateLimited $busy) {
            $this->retryLater($busy->retryAfter);
        } catch (ApplicationInvitationException|InvalidArgumentException $refused) {
            Log::warning('invitations: revoke refused', ['member_id' => $member->id, 'error' => $refused instanceof ApplicationInvitationException ? $refused->error->value : 'invalid_argument']);
        }
    }

    /** Release the job to try again; false once it has no attempts left. */
    private function retryLater(?int $retryAfter): bool
    {
        if ($this->attempts() >= $this->tries) {
            return false;
        }
        $this->release($retryAfter ?? SendInvitation::BACKOFF[min($this->attempts(), count(SendInvitation::BACKOFF)) - 1]);

        return true;
    }
}
