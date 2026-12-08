<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Whether to show the Admin settings link. Only the link: the page and admin.settings.get ask
 * ProviderAdministration on every request. Asking the provider on every page load would add a
 * round trip to each one, so the answer is kept in the session for a few minutes.
 */
final readonly class AdminNavigation
{
    private const string SESSION_KEY = 'admin_navigation';

    private const int TTL_SECONDS = 600;

    public function __construct(private ProviderAdministration $administration) {}

    public function visible(Request $request): bool
    {
        $user = $request->user();
        if (! config('agent_api.provider_administration_enabled') || ! $user instanceof User || ! $request->hasSession()) {
            return false;
        }

        $cached = $request->session()->get(self::SESSION_KEY);
        if (is_array($cached) && ($cached['user'] ?? null) === $user->id && ($cached['until'] ?? 0) > time()) {
            return ($cached['allowed'] ?? false) === true;
        }

        $allowed = $this->administration->allows($user);
        $request->session()->put(self::SESSION_KEY, ['user' => $user->id, 'allowed' => $allowed, 'until' => time() + self::TTL_SECONDS]);

        return $allowed;
    }
}
