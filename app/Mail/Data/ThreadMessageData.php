<?php

namespace App\Mail\Data;

use App\Support\InboundMail\ReplySubject;
use App\Support\Mail\Audience;
use Carbon\CarbonImmutable;

/**
 * One new message in an item conversation, as plain data (no models), so the mail can
 * be queued and rendered without touching the domain. The same instance is used for
 * every recipient; anything that differs per recipient is on ThreadMailRecipient.
 */
final class ThreadMessageData
{
    /**
     * @param  string  $messageId  the message's own id (ulid); becomes the Message-ID
     * @param  string|null  $itemDetail  e.g. "about $420"
     * @param  string|null  $claimSummary  e.g. "Claimed by Morgan"; never rendered to an owner-side recipient
     * @param  list<EarlierMessage>  $earlier  newest first; filtered per recipient
     */
    public function __construct(
        public readonly ReplySubject $subject,
        public readonly Audience $audience,
        public readonly string $messageId,
        public readonly string $listTitle,
        public readonly string $ownerName,
        public readonly string $itemName,
        public readonly string $authorName,
        public readonly string $body,
        public readonly CarbonImmutable $postedAt,
        public readonly string $conversationUrl,
        public readonly string $settingsUrl,
        public readonly ?string $itemDetail = null,
        public readonly ?string $claimSummary = null,
        public readonly array $earlier = [],
    ) {}
}
