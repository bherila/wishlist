<?php

namespace App\Http\Middleware;

use BWH\Auth\OAuth\Impersonation\ImpersonationContext;
use BWH\Auth\OAuth\OAuthClient;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A browser can apply form-action 'self' to every redirect after a POST.
 * Finish the form locally, then open the provider's end-session URL with a GET.
 * Wrap both the controller and the middleware that ends an expired view-as.
 */
final class FinishBrowserSignOut
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST') || ! $request->routeIs('logout') || $request->ajax()
            || ($request->getAcceptableContentTypes()[0] ?? null) !== 'text/html') {
            return $next($request);
        }

        $viewAs = ImpersonationContext::current($request);
        $response = $next($request);

        // Preserve local sign-out, Inertia and any HTML response from a newer package.
        if (! $response instanceof RedirectResponse || ! OAuthClient::isConfigured()) {
            return $response;
        }

        $oauth = app(OAuthClient::class);
        $target = $response->getTargetUrl();
        $expected = $viewAs?->endSessionUrl($oauth) ?? $oauth->endSessionUrl(url('/'));
        if ($target !== $expected) {
            return $response;
        }

        $page = response()->view('auth.signing-out', [
            'destination' => $target,
            'impersonating' => $viewAs !== null,
        ], 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
        foreach ($response->headers->getCookies() as $cookie) {
            $page->headers->setCookie($cookie);
        }

        return $page;
    }
}
