<?php

namespace App\Http\Controllers;

use App\Domain\Lists\Actions\ApplyPendingInvitations;
use App\Models\User;
use BWH\Auth\OAuth\AuthenticationRequirement;
use BWH\Auth\OAuth\OAuthIdentity;
use BWH\Auth\OAuth\Session\AuthenticationContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Test-only: signs the Playwright browser in as a seeded account. Registered by routes/e2e.php only. */
final class E2eLoginController extends Controller
{
    public function __invoke(Request $request, string $email): RedirectResponse
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        app(ApplyPendingInvitations::class)->handle($user, $user->email);

        auth()->login($user);
        $request->session()->regenerate();
        // Model a provider password sign-in for the browser's agent consent flow.
        AuthenticationContext::remember($request, new OAuthIdentity(
            provider: 'e2e',
            subject: (string) $user->getKey(),
            name: $user->name,
            email: $user->email,
            authTime: now()->getTimestamp(),
            amr: ['pwd'],
            acr: AuthenticationRequirement::ACR_SINGLE,
        ), $user);

        return redirect('/');
    }
}
