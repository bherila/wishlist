<?php

namespace App\Support;

/**
 * Whether the test-only sign-in route (routes/e2e.php) is registered. Two independent
 * switches must both be on: APP_ENV=testing and an explicit E2E_LOGIN_ENABLED=true, so a
 * stray flag in a real environment, or the test environment alone, opens nothing.
 */
final class E2eLogin
{
    public static function enabled(): bool
    {
        return self::allows(app()->environment(), config('e2e.login_enabled'));
    }

    public static function allows(string $environment, mixed $flag): bool
    {
        return $environment === 'testing' && ($flag === true || $flag === 'true');
    }
}
