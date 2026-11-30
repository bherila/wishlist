<?php

namespace App\Http\Controllers\Auth;

use BWH\Auth\Http\Controllers\RelyingPartyLoginController;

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
 * Override afterSignIn() to apply what the application promised a person before they had an
 * account, for example a pending invitation keyed by their normalised address
 * (docs/IDENTITY.md). Override landingUrl() for the page a sign-in lands on.
 */
final class OAuthLoginController extends RelyingPartyLoginController {}
