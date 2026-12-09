<?php

namespace App\Mail\Data;

/**
 * "{list} is a week away", as plain data. `unitsOpen`/`unitsWanted` are the guest
 * projection's unit counts ("3 of 9 still available"); they are null for anyone else, and the
 * mail says nothing about claims without them.
 */
final class EventReminderData
{
    public function __construct(
        public readonly string $recipientEmail,
        public readonly string $recipientName,
        public readonly string $ownerName,
        public readonly string $listTitle,
        public readonly string $eventDateLabel,
        public readonly string $listUrl,
        public readonly string $settingsUrl,
        public readonly ?int $unitsOpen = null,
        public readonly ?int $unitsWanted = null,
    ) {}

    /** "3 of 9 still available", or null when there is nothing to count or no guest counts. */
    public function guestCountLine(): ?string
    {
        if ($this->unitsOpen === null || $this->unitsWanted === null || $this->unitsWanted === 0) {
            return null;
        }

        return $this->unitsOpen.' of '.$this->unitsWanted.' still available';
    }
}
