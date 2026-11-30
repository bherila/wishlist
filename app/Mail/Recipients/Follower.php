<?php

namespace App\Mail\Recipients;

/** One follower of a thread subject, as the domain reports it at send time. */
final class Follower
{
    public function __construct(
        public readonly int $userId,
        public readonly string $email,
        public readonly string $name,
        // An owner of the subject's list: blind to `guests` messages.
        public readonly bool $ownerSide,
        public readonly bool $muted = false,
        // Still a current member of the list (not removed, invite accepted).
        public readonly bool $activeMember = true,
        // Has new-message email turned on in their notification preferences.
        public readonly bool $wantsEmail = true,
    ) {}
}
