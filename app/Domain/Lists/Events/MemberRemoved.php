<?php

namespace App\Domain\Lists\Events;

use App\Models\ListMember;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An owner removed a member. A listener rotates the member's reply tokens and, for a pending
 * invitation, revokes it at the provider.
 *
 * `providerInvitationId` is the invitation the removal ended, captured now: a queued listener
 * that runs after the same address was invited again must revoke that invitation and nothing
 * newer, and must leave the restored row alone.
 */
final class MemberRemoved implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public readonly ?int $providerInvitationId;

    public function __construct(public readonly ListMember $member, public readonly User $remover)
    {
        $this->providerInvitationId = $member->user_id === null ? $member->provider_invitation_id : null;
    }
}
