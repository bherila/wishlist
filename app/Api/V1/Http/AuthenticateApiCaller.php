<?php

declare(strict_types=1);

namespace App\Api\V1\Http;

use App\Api\V1\Auth\ApiPrincipal;
use App\Api\V1\Auth\ApiPrincipalResolver;
use App\Api\V1\Auth\InternalApiDispatch;
use App\Api\V1\Scopes;
use App\Models\User;
use BWH\Auth\Http\Middleware\RequireActiveProviderSession;
use BWH\Auth\OAuth\Server\OAuthProtectedResource;
use BWH\Auth\OAuth\Server\OAuthResourceIndicator;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who is calling /api/v1. Exactly one of, in order:
 *
 * 1. An MCP tool's in-process call ({@see InternalApiDispatch}): the MCP caller, with the
 *    MCP token's scopes. Never reachable from outside.
 * 2. A bearer token: Passport's `api` guard, accepting only a token bound to the REST
 *    resource (RFC 8707), with the scopes it was granted.
 * 3. The website's session cookie: the session, with CSRF verified on every unsafe
 *    method, carrying every REST scope.
 *
 * Anything else answers the RFC 9728 challenge that points at the REST resource's
 * metadata. The principal lands on the request for {@see ApiPrincipalResolver}, which
 * GateOperation asks for scopes.
 */
final class AuthenticateApiCaller
{
    public function __construct(private readonly InternalApiDispatch $internal) {}

    public function handle(Request $request, Closure $next): Response
    {
        $internal = $this->internal->principal();
        if ($internal !== null && $internal->user !== null) {
            Auth::setUser($internal->user);

            return $this->admit($request, $next, $internal);
        }

        OAuthResourceIndicator::expectFor($request, 'rest');

        if ($request->bearerToken() !== null) {
            $user = Auth::guard('api')->user();
            if (! $user instanceof User) {
                return $this->challenge($request);
            }
            Auth::setUser($user);
            $scopes = array_values(array_filter(Scopes::rest(), $user->tokenCan(...)));

            return $this->admit($request, $next, new ApiPrincipal($user, ApiPrincipal::VIA_TOKEN, $scopes));
        }

        if ($request->cookies->has((string) config('session.cookie'))) {
            return app(Pipeline::class)
                ->send($request)
                ->through([
                    EncryptCookies::class,
                    AddQueuedCookiesToResponse::class,
                    StartSession::class,
                    // As the web group does (authenticateSessions()): a session begun before
                    // the account's password hash changed is retired here too.
                    AuthenticateSession::class,
                    PreventRequestForgery::class,
                    RequireActiveProviderSession::class,
                ])
                ->then(function (Request $request) use ($next): Response {
                    $user = Auth::guard('web')->user();
                    if (! $user instanceof User) {
                        return $this->challenge($request);
                    }

                    return $this->admit($request, $next, new ApiPrincipal($user, ApiPrincipal::VIA_SESSION, Scopes::rest()));
                });
        }

        return $this->challenge($request);
    }

    private function admit(Request $request, Closure $next, ApiPrincipal $principal): Response
    {
        $request->attributes->set(ApiPrincipalResolver::ATTRIBUTE, $principal);
        $request->setUserResolver(static fn (): ?User => $principal->user);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function challenge(Request $request): Response
    {
        return OAuthProtectedResource::unauthenticated($request)
            ?? new JsonResponse(['message' => (new AuthenticationException)->getMessage()], 401, ['WWW-Authenticate' => 'Bearer']);
    }
}
