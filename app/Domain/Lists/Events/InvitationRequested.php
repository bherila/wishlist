<?php

namespace App\Domain\Lists\Events;

use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An owner invited someone (or asked to resend). The domain has only recorded the member row;
 * a listener sends the invitation email, and when `$member->user_id` is null (no account yet)
 * asks the identity provider to admit the address (docs/IDENTITY.md).
 */
final class InvitationRequested implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly ListMember $member,
        public readonly WishList $list,
        public readonly User $inviter,
        public readonly bool $resend = false,
        public readonly ?string $note = null,
    ) {}

    /** Whether the address already belongs to an account here (no provider invitation needed). */
    public function hasAccount(): bool
    {
        return $this->member->user_id !== null;
    }
}
