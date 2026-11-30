<?php

namespace App\Mail\Recipients;

use App\Support\InboundMail\ReplySubject;
use App\Support\Mail\Audience;

final class FollowerRecipientPolicy implements RecipientPolicy
{
    public function __construct(
        private readonly FollowerDirectory $followers,
    ) {}

    public function recipientsFor(ReplySubject $subject, Audience $audience, ?int $authorUserId): array
    {
        $recipients = [];
        $seen = [];

        foreach ($this->followers->followersOf($subject) as $follower) {
            if (! self::receives($follower, $audience, $authorUserId)) {
                continue;
            }

            $email = strtolower(trim($follower->email));
            if ($email === '' || isset($seen[$follower->userId]) || isset($seen[$email])) {
                continue;
            }
            $seen[$follower->userId] = true;
            $seen[$email] = true;
            $recipients[] = $follower;
        }

        return $recipients;
    }

    public static function receives(Follower $follower, Audience $audience, ?int $authorUserId): bool
    {
        // The core invariant: owners never get `guests` mail.
        if ($audience === Audience::Guests && $follower->ownerSide) {
            return false;
        }

        return $follower->userId !== $authorUserId
            && ! $follower->muted
            && $follower->activeMember
            && $follower->wantsEmail;
    }
}
