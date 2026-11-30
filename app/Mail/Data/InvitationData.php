<?php

namespace App\Mail\Data;

/** Everything the invitation email shows, as plain data. */
final class InvitationData
{
    /**
     * @param  string  $occasionLabel  e.g. "Birthday"
     * @param  string|null  $eventDateLabel  e.g. "March 14, 2027"
     * @param  string|null  $note  the inviter's note, plain text
     */
    public function __construct(
        public readonly string $inviterName,
        public readonly string $inviteeEmail,
        public readonly string $listTitle,
        public readonly string $occasionLabel,
        public readonly string $listUrl,
        public readonly ?string $eventDateLabel = null,
        public readonly ?int $itemCount = null,
        public readonly ?string $note = null,
        // Invited as a co-owner: owner-side, so the copy says nothing about what guests do.
        public readonly bool $inviteeIsOwner = false,
    ) {}
}
