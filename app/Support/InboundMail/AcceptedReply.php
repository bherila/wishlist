<?php

namespace App\Support\InboundMail;

use App\Support\Mail\Audience;
use Carbon\CarbonImmutable;

/** A reply that passed every check, ready to post. Plain data, so it can be queued. */
final class AcceptedReply
{
    public function __construct(
        public readonly ReplySubject $subject,
        public readonly int $authorUserId,
        public readonly Audience $audience,
        public readonly string $body,
        public readonly string $messageId,
        public readonly int $inboundEmailId,
        public readonly CarbonImmutable $receivedAt,
    ) {}
}
