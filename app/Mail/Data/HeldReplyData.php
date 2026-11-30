<?php

namespace App\Mail\Data;

/** The "confirm your reply" email, as plain data. */
final class HeldReplyData
{
    /**
     * @param  string  $fromAddress  the address the held reply came from (not verified)
     * @param  string  $confirmUrl  signed and expiring; opens a page that shows the reply before posting it
     */
    public function __construct(
        public readonly string $recipientEmail,
        public readonly string $recipientName,
        public readonly string $itemName,
        public readonly string $listTitle,
        public readonly string $fromAddress,
        public readonly string $confirmUrl,
        public readonly string $expiresLabel,
    ) {}
}
