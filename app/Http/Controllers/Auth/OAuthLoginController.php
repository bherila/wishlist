<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Lists\Actions\ApplyPendingInvitations;
use App\Domain\Lists\Invitations\ListLinks;
use App\Models\User;
use BWH\Auth\Http\Controllers\RelyingPartyLoginController;
use BWH\Auth\OAuth\OAuthClient;
use BWH\Auth\OAuth\OAuthIdentity;
use BWH\Auth\Support\IntendedUrl;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in, callback and sign-out through the shared identity provider. The package's
 * controller does the work, in this order: exchange the code, refuse an unproven address,
 * find the account by (provider, subject) only, refuse an account User::canLogin() rejects,
 * log in on a regenerated session, record the provider-session baseline, then afterSignIn().
 *
 * An address never adopts an existing account: a sign-in whose address another account
 * already holds is refused with a 409, and an operator links the two with
 * `php artisan oauth:bind-subject <id> <subject>` if they are the same person.
 *
 * afterSignIn() applies what the application promised a person before they had an account:
 * pending list invitations keyed by their normalised address (docs/IDENTITY.md, docs/DOMAIN.md).
 * Override landingUrl() for the page a sign-in lands on.
 */
final class OAuthLoginController extends RelyingPartyLoginController
{
    public function login(Request $request, OAuthClient $oauth): View
    {
        // Only the fixed sign-in route goes to the provider. Keep the return path here.
        IntendedUrl::remember($request);

        return view('auth.login', [
            'switchAccountUrl' => $oauth->endSessionUrl(route('oauth.redirect')),
        ]);
    }

    /**
     * Bind pending list invitations to the account, by the address the provider has proven.
     * The package already refuses an address reported unverified; an absent claim is not proof
     * either, so none is applied without an explicit `email_verified: true`.
     */
    protected function afterSignIn(Request $request, Authenticatable $account, OAuthIdentity $identity): void
    {
        if (! $account instanceof User) {
            return;
        }
        if ($identity->emailVerified === true) {
            app(ApplyPendingInvitations::class)->handle($account, $identity->email);
        }
        // Lists of links they used at the provider, which does not depend on the address.
        app(ListLinks::class)->claimFor($account);
    }

    /**
     * Still a 403 with nothing written and no session, but one that tells the person what to
     * do: an account an administrator created at the provider starts with an unproven address,
     * and a bare "Forbidden" gave them no way forward.
     */
    protected function unverifiedEmailResponse(Request $request, OAuthIdentity $identity): Response
    {
        $base = config('bherila-auth.oauth_client.base_url');

        return response()->view('auth.unverified-email', [
            'email' => $identity->email,
            'resetUrl' => is_string($base) && $base !== '' ? rtrim($base, '/').'/forgot-password' : null,
        ], 403)->header('Cache-Control', 'private, no-store');
    }
}
