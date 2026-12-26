<?php

use App\Api\V1\Http\AuthenticateApiCaller;
use App\Http\Middleware\FinishBrowserSignOut;
use App\Support\SignIn;
use BWH\Auth\Http\Middleware\ExpectOAuthResource;
use BWH\Auth\Http\Middleware\RequireActiveProviderSession;
use BWH\Auth\OAuth\Server\OAuthProtectedResource;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel sorts Authenticate ahead of unlisted middleware, so without this the MCP
        // route's `auth:api` throws before ExpectOAuthResource has named the route's
        // resource, and the 401 carries no RFC 9728 challenge.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: ExpectOAuthResource::class);

        // Retire a session whose password hash changed since it began.
        $middleware->authenticateSessions();

        // A guest asking for a protected page signs in and comes back to it. Without a
        // provider client there is no sign-in page, so the guest goes home instead.
        $middleware->redirectGuestsTo(fn (Request $request): string => SignIn::available()
            ? route('login', ['redirect' => $request->fullUrl()])
            : url('/'));

        // The router runs priority-listed middleware first, so a throttle would run before
        // AuthenticateApiCaller and key every /api/v1 caller by address. Identify the caller first.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: AuthenticateApiCaller::class);

        // End a session whose provider identity was disabled, deleted, reset or ungranted.
        // A no-op until BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED (or a recorded cutover);
        // the `logout` route is always let through (bherila-auth.provider_identity).
        //
        // Then a generous backstop on every web write, in its own bucket
        // (App\Support\RateLimits); routes that send mail keep a tighter limiter of their own.
        $middleware->web(append: [RequireActiveProviderSession::class, 'throttle:web-writes', FinishBrowserSignOut::class]);

        // The global TrimStrings and ConvertEmptyStringsToNull walk every string of a request
        // body before any route middleware runs. The Brevo inbound webhook's route throttles
        // and authenticates first (VerifyBrevoInboundToken), so a request without the token
        // must not cost that walk; and a mail body is copied verbatim, not trimmed.
        $brevoInbound = fn (Request $request): bool => $request->is('api/inbound-mail/brevo');
        $middleware->trimStrings(except: [$brevoInbound]);
        $middleware->convertEmptyStringsToNull(except: [$brevoInbound]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // An unauthenticated agent request answers the RFC 9728 challenge naming its own
        // resource's metadata (ExpectOAuthResource on /api/v1 and /api/v1/mcp).
        $exceptions->render(fn (AuthenticationException $exception, Request $request) => OAuthProtectedResource::unauthenticated($request));

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
