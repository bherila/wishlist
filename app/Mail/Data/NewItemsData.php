<?php

namespace App\Mail\Data;

/** "New on {list}", as plain data. Item names only: nothing about who is getting what. */
final class NewItemsData
{
    /** @param  list<string>  $itemNames */
    public function __construct(
        public readonly string $recipientEmail,
        public readonly string $recipientName,
        public readonly string $ownerName,
        public readonly string $listTitle,
        public readonly array $itemNames,
        public readonly int $moreCount,
        public readonly string $listUrl,
        public readonly string $settingsUrl,
    ) {}
}
