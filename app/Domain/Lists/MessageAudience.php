<?php

namespace App\Domain\Lists;

/**
 * Who may read a message. `Guests` ("Family only", the default) is never shown to, sent to or
 * counted for an owner. `Everyone` ("Ask the owner") is. Owner-authored messages are always
 * `Everyone`.
 */
enum MessageAudience: string
{
    case Guests = 'guests';
    case Everyone = 'everyone';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }
}
