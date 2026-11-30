<?php

namespace App\Support\InboundMail\Contracts;

use App\Support\InboundMail\ReplySubject;

/**
 * What the inbound pipeline needs to know about people, answered by the domain.
 *
 * The default (App\Support\InboundMail\UserReplyParticipants) reads `users.email` and
 * treats nobody as owner-side; the domain binds its own implementation backed by
 * `ListViewer` once list membership exists.
 */
interface ReplyParticipants
{
    /** The bound recipient's current verified address, or null when the account is gone. */
    public function emailFor(int $userId): ?string;

    /**
     * Is this user owner-side for the subject (an owner of the item's list)? An
     * owner-side reply always lands in the `everyone` audience.
     */
    public function isOwnerSide(ReplySubject $subject, int $userId): bool;
}
