<?php

namespace App\Support;

use App\Api\V1\Auth\InternalApiDispatch;
use App\Api\V1\Operations;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Named rate limiters, registered from AppServiceProvider::boot(). Each keys its own bucket:
 * an unprefixed `throttle:N,M` shares one per-user (or per-IP) counter with every other
 * unprefixed throttle, so routes use one of these or a prefixed throttle
 * (tests/Feature/Security/RouteThrottleCensusTest.php).
 */
final class RateLimits
{
    /** Writes one account (or, for a guest, one address) may make across the web app per minute. */
    public const WEB_WRITES_PER_MINUTE = 300;

    /** Sign-in starts and callbacks one address may make per minute. */
    public const SIGN_IN_PER_MINUTE = 20;

    /** Sign-outs one account (or, signed out already, one address) may make per minute. */
    public const SIGN_OUT_PER_MINUTE = 20;

    /** Push subscribe/unsubscribe calls one account may make per minute. */
    public const PUSH_SUBSCRIPTIONS_PER_MINUTE = 20;

    /** Notification preference updates one account may make per minute. */
    public const NOTIFICATION_PREFERENCES_PER_MINUTE = 30;

    /** /api/v1, per caller. An MCP tool's in-process call was counted by the MCP route. */
    public const API_PER_MINUTE = 120;

    /** Operations that email someone (invite, resend), per caller. */
    public const API_INVITES_PER_HOUR = 30;

    /** One API write operation, per caller. */
    public const API_WRITE_PER_MINUTE = 60;

    public const MCP_PER_MINUTE = 120;

    public const OPENAPI_PER_MINUTE = 60;

    public const OAUTH_REGISTER_PER_HOUR = 10;

    public const OAUTH_TOKEN_PER_MINUTE = 60;

    /** Held-reply confirm page views and confirmations one address may make per minute. */
    public const HELD_REPLIES_PER_MINUTE = 10;

    /** One-click unsubscribes one address may make per minute. */
    public const MAIL_UNSUBSCRIBE_PER_MINUTE = 30;

    /** Invitation link reads one account may make per minute. */
    public const INVITATION_LINKS_PER_MINUTE = 30;

    /** List links one account may make or cancel per minute (InvitationLimits caps the day). */
    public const LIST_LINKS_PER_MINUTE = 20;

    /** Openings of list links from one address, which a house full of guests may share. */
    public const JOIN_PER_MINUTE = 60;

    /**
     * Brevo inbound webhook deliveries one address may make per minute. Brevo retries a
     * 429 (10 minutes later, then 1, 2 and 8 hours), so a burst is delayed, not lost.
     */
    public const BREVO_INBOUND_PER_MINUTE = 60;

    public static function register(): void
    {
        RateLimiter::for('api', fn (Request $request): Limit => app(InternalApiDispatch::class)->principal() !== null
            ? Limit::none()
            : Limit::perMinute(self::API_PER_MINUTE)->by(self::actor($request)));
        // Each API write's own bucket (Operations::limiter()); MCP tool calls count too.
        foreach (Operations::definitions() as $operation) {
            $limiter = Operations::limiter($operation);
            if ($limiter !== null && ! isset(Operations::SHARED_LIMITERS[$operation->id])) {
                RateLimiter::for($limiter, fn (Request $request): Limit => Limit::perMinute(self::API_WRITE_PER_MINUTE)->by(self::actor($request)));
            }
        }
        RateLimiter::for('api-invites', fn (Request $request): Limit => Limit::perHour(self::API_INVITES_PER_HOUR)->by(self::actor($request)));
        RateLimiter::for('mcp', fn (Request $request): Limit => Limit::perMinute(self::MCP_PER_MINUTE)->by(self::actor($request)));
        RateLimiter::for('openapi', fn (Request $request): Limit => Limit::perMinute(self::OPENAPI_PER_MINUTE)->by('ip:'.$request->ip()));
        RateLimiter::for('oauth-token', fn (Request $request): Limit => Limit::perMinute(self::OAUTH_TOKEN_PER_MINUTE)->by('ip:'.$request->ip()));
        RateLimiter::for('oauth-register', fn (Request $request): Limit => Limit::perHour(self::OAUTH_REGISTER_PER_HOUR)->by('ip:'.$request->ip()));

        // The backstop on every web route (bootstrap/app.php): a write with no limiter of its
        // own still cannot be repeated without bound. Its bucket is separate from every
        // route's own limiter, and generous, so no ordinary session reaches it. Reads are
        // not counted. Routes that send mail, notify others or are expensive still need a
        // tighter limiter of their own.
        RateLimiter::for('web-writes', function (Request $request): Limit {
            if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                return Limit::none();
            }

            return Limit::perMinute(self::WEB_WRITES_PER_MINUTE)->by(self::actor($request));
        });

        // /oauth/redirect and /oauth/callback: each round trip costs a provider token
        // exchange and an identity request.
        RateLimiter::for('sign-in', fn (Request $request): Limit => Limit::perMinute(self::SIGN_IN_PER_MINUTE)
            ->by('ip:'.$request->ip()));

        RateLimiter::for('sign-out', fn (Request $request): Limit => Limit::perMinute(self::SIGN_OUT_PER_MINUTE)
            ->by(self::actor($request)));

        self::registerPush();
        self::registerMailLinks();
    }

    /** Links people follow from emails, signed, with no session: limited per address. */
    private static function registerMailLinks(): void
    {
        RateLimiter::for('held-replies', fn (Request $request): Limit => Limit::perMinute(self::HELD_REPLIES_PER_MINUTE)
            ->by('ip:'.$request->ip()));
        RateLimiter::for('mail-unsubscribe', fn (Request $request): Limit => Limit::perMinute(self::MAIL_UNSUBSCRIBE_PER_MINUTE)
            ->by('ip:'.$request->ip()));
        RateLimiter::for('invitation-links', fn (Request $request): Limit => Limit::perMinute(self::INVITATION_LINKS_PER_MINUTE)
            ->by(self::actor($request)));
        RateLimiter::for('list-links', fn (Request $request): Limit => Limit::perMinute(self::LIST_LINKS_PER_MINUTE)
            ->by(self::actor($request)));
        RateLimiter::for('join', fn (Request $request): Limit => Limit::perMinute(self::JOIN_PER_MINUTE)
            ->by('ip:'.$request->ip()));
        // Brevo's inbound webhook, before its token is checked: a guess costs a request.
        RateLimiter::for('inbound-mail-brevo', fn (Request $request): Limit => Limit::perMinute(self::BREVO_INBOUND_PER_MINUTE)
            ->by('ip:'.$request->ip()));
    }

    private static function registerPush(): void
    {
        RateLimiter::for('push-subscriptions', fn (Request $request): Limit => Limit::perMinute(self::PUSH_SUBSCRIPTIONS_PER_MINUTE)
            ->by(self::actor($request)));
        RateLimiter::for('notification-preferences', fn (Request $request): Limit => Limit::perMinute(self::NOTIFICATION_PREFERENCES_PER_MINUTE)
            ->by(self::actor($request)));
    }

    private static function actor(Request $request): string
    {
        $user = $request->user();

        return $user !== null ? 'user:'.$user->getAuthIdentifier() : 'ip:'.$request->ip();
    }
}
