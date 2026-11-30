<?php

namespace App\Mail\Recipients;

use App\Support\InboundMail\ReplySubject;
use App\Support\Mail\Audience;

/**
 * Who receives the email for one new message, computed at send time.
 *
 * Contract every implementation keeps: an owner-side follower never receives a
 * `guests`-audience message, the author never receives their own, and a muted,
 * removed or opted-out follower receives nothing.
 */
interface RecipientPolicy
{
    /**
     * @return list<Follower>
     */
    public function recipientsFor(ReplySubject $subject, Audience $audience, ?int $authorUserId): array;
}
