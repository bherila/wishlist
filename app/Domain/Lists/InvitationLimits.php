<?php

namespace App\Domain\Lists;

use App\Models\User;
use App\Models\WishList;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;

/** Invitations send mail and ask the provider to admit an address: capped per inviter and per list per day. */
final class InvitationLimits
{
    public const PER_INVITER_PER_DAY = 50;

    public const PER_LIST_PER_DAY = 100;

    public static function hit(User $inviter, WishList $list): void
    {
        $keys = [
            'invitations:inviter:'.$inviter->id => self::PER_INVITER_PER_DAY,
            'invitations:list:'.$list->id => self::PER_LIST_PER_DAY,
        ];

        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new ThrottleRequestsException('Too many invitations today. Try again tomorrow.');
            }
        }
        foreach (array_keys($keys) as $key) {
            RateLimiter::hit($key, 86400);
        }
    }
}
