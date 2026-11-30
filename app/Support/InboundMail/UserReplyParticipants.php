<?php

namespace App\Support\InboundMail;

use App\Models\User;
use App\Support\InboundMail\Contracts\ReplyParticipants;

/**
 * The default participants: the bound address is the account's email, and nobody is
 * owner-side. The domain replaces this with a ListViewer-backed implementation.
 */
final class UserReplyParticipants implements ReplyParticipants
{
    public function emailFor(int $userId): ?string
    {
        $email = User::query()->whereKey($userId)->value('email');

        return is_string($email) ? $email : null;
    }

    public function isOwnerSide(ReplySubject $subject, int $userId): bool
    {
        return false;
    }
}
