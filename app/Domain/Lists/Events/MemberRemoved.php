<?php

namespace App\Domain\Lists\Events;

use App\Models\ListMember;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An owner removed a member. A listener rotates the member's reply tokens and, for a pending
 * invitation, revokes it at the provider.
 */
final class MemberRemoved implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ListMember $member, public readonly User $remover) {}
}
