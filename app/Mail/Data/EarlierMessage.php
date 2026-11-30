<?php

namespace App\Mail\Data;

use App\Support\Mail\Audience;

/** A previous message in the thread, shown under "Earlier". */
final class EarlierMessage
{
    public function __construct(
        public readonly string $authorName,
        public readonly string $body,
        public readonly Audience $audience,
    ) {}
}
