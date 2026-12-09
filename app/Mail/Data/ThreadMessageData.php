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
     * @param  string|null  $itemDetail  e.g. "Size: M · about $420"
     * @param  string|null  $guestOnlyDetail  e.g. who is getting it; never given to an owner-side recipient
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
        public readonly ?string $guestOnlyDetail = null,
        public readonly array $earlier = [],
    ) {}

    /**
     * The same message with everything an owner must not see removed: the guest-only
     * detail and every `guests`-lane message in the history.
     */
    public function forOwnerSide(): self
    {
        return new self(
            subject: $this->subject,
            audience: $this->audience,
            messageId: $this->messageId,
            listTitle: $this->listTitle,
            ownerName: $this->ownerName,
            itemName: $this->itemName,
            authorName: $this->authorName,
            body: $this->body,
            postedAt: $this->postedAt,
            conversationUrl: $this->conversationUrl,
            settingsUrl: $this->settingsUrl,
            itemDetail: $this->itemDetail,
            guestOnlyDetail: null,
            earlier: array_values(array_filter($this->earlier, fn (EarlierMessage $m): bool => $m->audience === Audience::Everyone)),
        );
    }
}
