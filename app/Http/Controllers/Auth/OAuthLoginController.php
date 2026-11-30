<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Lists\Actions\ApplyPendingInvitations;
use App\Models\User;
use BWH\Auth\Http\Controllers\RelyingPartyLoginController;
use BWH\Auth\OAuth\OAuthIdentity;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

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
    /**
     * Bind pending list invitations to the account, by the address the provider has proven.
     * The package already refuses an address reported unverified; an absent claim is not proof
     * either, so nothing is applied without an explicit `email_verified: true`.
     */
    protected function afterSignIn(Request $request, Authenticatable $account, OAuthIdentity $identity): void
    {
        if (! $account instanceof User || $identity->emailVerified !== true) {
            return;
        }

        app(ApplyPendingInvitations::class)->handle($account, $identity->email);
    }
}
