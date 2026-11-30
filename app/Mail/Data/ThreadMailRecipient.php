<?php

namespace App\Mail\Data;

use App\Mail\Recipients\Follower;

/** Who one copy of a thread email goes to, and the per-recipient links it carries. */
final class ThreadMailRecipient
{
    /**
     * @param  string|null  $replyAddress  the recipient's own `r-<token>@` address (ReplyAddress::issue), or null for no reply-by-email
     * @param  string  $unsubscribeUrl  one-click URL (POST, RFC 8058) that mutes this item for this recipient
     */
    public function __construct(
        public readonly string $email,
        public readonly string $name,
        public readonly bool $ownerSide,
        public readonly ?string $replyAddress,
        public readonly string $unsubscribeUrl,
    ) {}

    public static function fromFollower(Follower $follower, ?string $replyAddress, string $unsubscribeUrl): self
    {
        return new self($follower->email, $follower->name, $follower->ownerSide, $replyAddress, $unsubscribeUrl);
    }
}
