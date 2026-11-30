<?php

namespace App\Domain\Lists;

enum Occasion: string
{
    case Birthday = 'birthday';
    case Christmas = 'christmas';
    case Wedding = 'wedding';
    case BabyShower = 'baby_shower';
    case MothersDay = 'mothers_day';
    case FathersDay = 'fathers_day';
    case Anniversary = 'anniversary';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }
}
