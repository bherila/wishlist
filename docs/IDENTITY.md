# Identity: signing in through the identity provider

Applications built from this template do not keep passwords. People sign in at a standalone
identity provider (OAuth 2.0 authorization code with S256 PKCE), and the application is a
relying party through `bherila/auth-laravel`. The template already has the wiring:

| Piece | Where |
|---|---|
| Sign-in, callback, sign-out | `App\Http\Controllers\Auth\OAuthLoginController` (extends the package's `RelyingPartyLoginController`) |
| Routes | `routes/web.php`: `GET /login`, `GET /oauth/redirect`, `GET /oauth/callback` (404 until configured; `throttle:sign-in`), `POST /logout` (`throttle:sign-out`) |
| Account binding | `users.oauth_provider` + `users.oauth_subject`, unique together and compared exactly |
| Account gate | `User::canLogin()` (refuses `disabled_at`) |
| Session checks | `authenticateSessions()` and `RequireActiveProviderSession` in `bootstrap/app.php` |
| Package overrides | `config/bherila-auth.php`: local credential, passkey and two-factor routes off; verified email required |
| Tests | `tests/Feature/Auth/OAuthSignInTest.php` (a faked provider) |

Which provider instance a real application uses, its host names and its credentials belong
in the operator's private notes, never in an application's repository, issues or pull
requests. Examples here use `*.example.test`.

The stack is Laravel 13 on PHP 8.5, which is also what `bherila/auth-laravel` requires.

## Browser sign-out and account switching

The sign-out form posts locally. After the session ends, the browser opens the provider's
end-session URL in a new navigation. A direct redirect from the POST can be blocked by
the page's same-origin form policy. The short HTML response has a fallback link, allows
no caching and sends no referrer. Stopping a view-as session ends only the impersonation.

The login page also offers “Use another account”. The provider signs out this browser
and returns to the fixed sign-in route. A validated local destination stays in the
application session until sign-in completes.

## Choose an instance: shared or dedicated

- **Shared instance.** For an application whose users are the same people as the operator's
  other applications, administered by the same person. Adding it costs one OAuth client,
  the grants, and a registry entry on the provider. There is nothing new to deploy.
- **Dedicated instance.** When any of these hold:
  - a different organisation owns the users;
  - the application's data must not share a blast radius with other applications;
  - it needs its own branding, sign-in domain or passkey relying party;
  - it needs a staging identity provider paired with a staging deployment.

  Nothing carries over between instances. People enrol their passkeys again.

## Connect the application

1. Ask the provider's operator for a confidential client whose redirect URI is the
   application's exact callback, and for grants for the people who should sign in.
2. Set, in the server's `.env` (never in the repository):

   ```dotenv
   OAUTH_PROVIDER=example-id                 # chosen once per provider instance; never change it
   OAUTH_PROVIDER_URL=https://id.example.test
   OAUTH_CLIENT_ID=
   OAUTH_CLIENT_SECRET=                      # written straight into .env, never printed
   OAUTH_REDIRECT_URI="${APP_URL}/oauth/callback"
   OAUTH_PROVIDER_ISSUER=                    # only if the issuer differs from the URL
   BHERILA_AUTH_OAUTH_REQUIRE_VERIFIED_EMAIL=true
   ```

   The sign-in routes answer 404 until `OAUTH_PROVIDER`, `OAUTH_PROVIDER_URL` and
   `OAUTH_CLIENT_ID` are set, so local development and an unregistered deploy show no
   outage. `deploy.yml` refuses to deploy without the four `OAUTH_*` client keys.
3. Deploy. The migrations add the binding columns and the provider-session tables.
4. Once the provider's identity-status endpoint is reachable from the application, set
   `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=true` with a cache store every web worker shares.
   From then on a session whose provider identity was disabled, deleted, reset or ungranted
   ends on its next request. The package's `docs/provider-session-verification.md` has the
   details, including locking enforcement on after cutover.

### A stable provider name

`OAUTH_PROVIDER` is half of every account's key: accounts are found by
(`OAUTH_PROVIDER`, `sub`). Pick a short name per provider instance and keep it forever. A new
value makes every existing account look unbound, and the next sign-in of each is refused as
an address collision. Moving an application to a different instance is a migration of the
bindings, not an edit of this value.

### Verified email, and why an address never adopts an account

The callback refuses an identity whose address the provider has not proven
(`email_verified: true`; with `BHERILA_AUTH_OAUTH_REQUIRE_VERIFIED_EMAIL=true` an absent claim
is refused too), before anything is written. Invitations are applied by address, so an
unproven address could otherwise claim someone else's invitation.

An existing account is never adopted because it shares an address. If another account
already holds the address a sign-in asserts, the sign-in is refused with a 409 and the
operator log names the row ids. If the two are the same person, an operator links them:

```sh
php artisan oauth:bind-subject <user-id> <subject>
```

### Gating accounts

`User::canLogin()` is asked on every sign-in, after the account is resolved and before the
session starts. The template refuses accounts with `disabled_at` set, with a 403. Add any
other application rule there (approval, age, a ban), not in the controller. A new account
gets no role: the provider admits whoever it vouches for, so existing is not authority.

## Inviting people who have no account yet

A family list, a shared project or a client portal needs to invite someone by email before
they have ever signed in. The provider has no open sign-up, so an invitation is two promises:

- **the provider's**, to admit that address to this application's sign-in client (and
  nothing else), and to email the person a link;
- **the application's**, to give that person what they were invited to when they first sign
  in with a matching address.

The package's `BWH\Auth\OAuth\Invitations\ApplicationInvitations` client asks the provider
(`create`, `resend`, `revoke`); its `docs/application-invitations.md` is the full contract. The
application side:

1. **Decide first.** Check that the person asking may invite (they own the list, manage the
   project) before calling the provider; the provider relies on that check.
2. **Ask the provider**, naming the person asking by their provider subject:

   ```php
   $issued = app(ApplicationInvitations::class)->create($inviter->oauth_subject, $email);
   ```

   The provider emails the acceptance link (`$issued->emailSent`). The link is also returned
   (`$issued->link()`) as a bearer credential for the inviter alone: never log it, never return
   it to an automated agent, and keep it encrypted if you store it.
3. **Keep a pending row of your own**, keyed by the normalised address (trimmed,
   lower-cased), with what the invitation grants, who asked, and the provider's invitation id
   for resend and revoke. A new invitation to the same address supersedes the pending one,
   as it does at the provider.
4. **Apply it in `afterSignIn()`**, which runs only for a completed sign-in, and only for a
   proven address:

   ```php
   protected function afterSignIn(Request $request, Authenticatable $account, OAuthIdentity $identity): void
   {
       app(PendingInvitations::class)->applyTo($account, $identity->email);
   }
   ```

   Look the pending rows up by the normalised address, grant what they promise, and mark
   them accepted, in one transaction. The provider admits only people it has granted to
   this application's client, so a first sign-in without a pending row is someone the
   operator granted directly; give them nothing until the application decides.
5. **Handle refusals.** Every failure is an `ApplicationInvitationException` subclass: tell the
   inviter when invitations are unavailable or rate limited, show validation errors, and
   alert an operator on misconfiguration. Test with `BWH\Auth\Testing\FakeApplicationInvitations::swap()`.
6. **Throttle the route** that creates invitations with a dedicated limiter: it sends mail.

In Wishlist, `App\Listeners\Lists\SendInvitation` makes the call for a pending member. The row
keeps the provider's invitation id, the link (an `encrypted` cast, `$hidden`), who asked, and
`provider_invitation_status`: `sent`, `link_only` (the provider did not email it), `retrying`
(the provider was unavailable, rate limited or busy; the queue tries again) or `failed` (with
`provider_invitation_error`; a resend tries again). `GET /lists/{list}/members/{member}/invitation`
(session only, owners) reports that state, and returns the link only to the person whose
request produced it. Signing in with the invited address binds the row and drops the link;
removing the member revokes the invitation at the provider.

The provider keeps one pending invitation per address, and a new create supersedes it, but the
same address can be pending on several lists. So the invitation belongs to the address: inviting
it again, on any list, resends the address's newest invitation rather than creating one, and the
result is written to every pending row of that address. A resend replaces the link, so each row
keeps it only if its inviter is the one who asked. Removing the address from a list revokes the
invitation only when no other list is still waiting for it. Issuing and revoking for one address
run one at a time (auth-laravel's `AddressInvitations`, a cache lock keyed by a hash of the address), so a
revoke never lands between another list's resend of the same invitation and the rows that share
it; a worker that cannot get the address in time retries like one facing a busy provider.

Application configuration (`.env`):

```dotenv
BHERILA_AUTH_INVITATION_KEY_ID=example-app-2026
BHERILA_AUTH_INVITATION_PRIVATE_KEY_PATH=/home/example/.config/example-app/invitations.pem
```

The client authenticates with the sign-in client's own id and secret (client credentials,
scope `invitations:admit`) and signs an actor assertion with this key.

### Operator steps on the provider

Invitations are off for every application until the provider's operator enables them, one
application at a time, after the application's side is deployed with the feature unused:

1. Generate an RS256 key pair (2048 bits or more) for invitations alone, separate from every
   other key. The private key goes into the application's secret store and the path above;
   the public key goes onto the provider host, outside its web root.
2. Pin the public key on the provider under a key id, for this application's registry entry.
3. Allow the client credentials grant on the application's confidential sign-in client (and
   `invitations:admit` in its scope ceiling, if it has one).
4. List the application for invitations, rebuild the provider's configuration cache, and run
   its readiness check until every column says yes. The provider's mailer must deliver.
5. Invite a test address end to end before telling the application's users.

The provider's own `docs/application-invitations.md` names the exact settings and commands.

## Optional: let the provider manage access (delegated access, contract v3)

The provider's access pages can read and change who may do what inside the application,
through an endpoint the package serves: `POST /application-access`, contract version 3. The
application supplies only what is its own, an adapter that decides every authorization:

1. Implement `BWH\Auth\OAuth\DelegatedAccess\ApplicationAccessAdapter` and bind it in a service
   provider's `register()`. Without a binding there is no route.
2. Publish and apply the delegated-access migrations (`vendor:publish
   --tag=bherila-auth-delegated-access-migrations`): the nonce table and the operation receipts
   table. Writes are refused until the receipts table exists.
3. Set `DELEGATED_ACCESS_ENABLED`, `DELEGATED_ACCESS_ISSUER` (the sign-in provider's exact
   issuer), `DELEGATED_ACCESS_ENDPOINT`, `DELEGATED_ACCESS_APPLICATION` and
   `DELEGATED_ACCESS_PUBLIC_KEYS`. Leave `DELEGATED_ACCESS_WRITES_ENABLED` off until reads are
   verified: a new deployment is read-only.
4. Schedule `bherila-auth:prune-delegated-nonces` daily.

The adapter answers `capabilities`, `subjects`, `workspaces`, `read`, `update` and `remove`;
the package verifies the provider's signed assertion, consumes its nonce, deduplicates writes
by `operation_id`, and validates every answer before sending it. The package README's
"Delegated application access" sections are the contract. The operator then adds the
endpoint to the provider's applications list.

## Alternative: an embedded provider

An application whose people belong to nobody else can embed the provider instead of using a
standalone one: `bherila/auth-manager` installed as a Composer package, mounted under a path
such as `/auth`, with its tables on their own connection. The application stays a relying
party and signs in exactly as above; only `OAUTH_PROVIDER_URL` and the issuer change (for
example `https://app.example.test/auth`), and the deploy runs the provider's migrations too
(`run-auth-manager-migrations: true` on the deploy action). An embedded instance can later
move to a standalone deployment with its accounts intact. Prefer a standalone instance unless
there is a reason not to: one deploy then carries both the application and everyone's sign-in.

## Agent OAuth consent and browser redirects

The agent authorization server is separate from provider sign-in: the provider authenticates a
person, then this application issues the agent's scoped, resource-bound credential.

Chromium checks `form-action` across the redirects after the consent form submits. A blanket
`form-action 'self'` lets approval issue a code but blocks the browser from returning it to an
external client. `OAuthConsentRedirect` captures the selected callback only when Passport renders
its validated consent view. The CSP preset admits that callback's origin for form submission on
that page alone; unrelated pages retain their policy. It uses the same redirect validator as
Passport, including native loopback port changes. Callback query values, codes and state are never
included in the policy, and registration, PKCE, scope and REST/MCP audience checks remain in force.

`OAuthConsentPolicyTest` covers the allowlist boundary. The hosted Chromium tests follow real
approval and cancellation across origins; approval then exchanges the code, connects to MCP,
refreshes, and verifies that the MCP token cannot open the REST resource. They use ephemeral keys
and a disposable SQLite database, and serve the synthetic callback from a second loopback origin.

## Optional administrative owner setup through MCP

An operator may explicitly opt in to trusting every current administrator of the
configured provider for Wishlist owner setup. Set
`WISHLIST_PROVIDER_ADMINISTRATION_ENABLED=true` and have the provider operator allow
this application's exact static client ID in
`AUTH_MANAGER_PROVIDER_AUTHORITY_CLIENTS`. Both switches are required; ordinary
provider sign-in grants do not turn this on.

After an administrator authenticates an MCP connection, its discovery and instructions
include owner-setup tools. Start with `admin_users_search`, confirm the returned person,
and use `admin_lists_list` / `admin_lists_get` to choose a list, or `admin_lists_create`
to create one owned by that person. `admin_items_create`, `admin_items_update`,
`admin_items_delete`, `admin_items_reorder` and `admin_lists_update` handle setup.
`admin_members_list` (a read, so through `call_operation`) shows who is on a list the named person owns, with member ids and
roles; `admin_members_update` makes a member a co-owner or a guest (never refused because of
claims, which would reveal them; the last owner cannot become a guest). The server operator can do the
same from a shell with `php artisan lists:members {list} [show|invite|role]`, which runs
the same actions as the list's owner and audits as a console run, or as `--admin=<email>`.
`admin_members_invite` invites people to a list the named person owns, as that person,
as guests or (`role: owner`) co-owners:
the invitation email, the provider sign-up, the daily invitation limits and the list's
history name the owner, and the audit names the administrator too. It needs the
`members:write` scope. An administrator who is not on a list and calls the ordinary
`members_invite` on it gets a 403 that points here; anyone else not on a list still
gets a 404, so the list's existence is never confirmed to them.
Read tools in core listing mode are reached through `search_operations` and
`call_operation` (or `execute_code`, which chains them in one script), as with other reads. Write tools are separate so clients can request
confirmation. Connections need the appropriate list read/write or members:write OAuth scope.

Only existing local accounts with an active provider binding may be selected. The
administrator is not added as an owner or guest. Existing lists require the named
person to be an owner, and results hide claims and family-only messages. Writes audit
the real administrator and the owner. Disconnect/reconnect or refresh your client's
tool list if it cached discovery before the feature was enabled. Provider authority
is checked again on subsequent requests, so a cached tool cannot preserve removed access.
