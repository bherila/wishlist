# Security assumptions

What this template trusts and does not verify itself. Each entry names the code that makes the
assumption, so a change to that code is a prompt to revisit the entry. The invariants CI
enforces are listed under "Security invariants" in [AGENTS.md](AGENTS.md). An app built from
this template adds its own entries here, such as what its identity provider verifies, and
removes any that no longer hold.

## Deployment

- **Only `main` can deploy, provided the repository settings say so.** `deploy.yml` runs on
  `push` to `main` alone, and `WorkflowCredentialCensusTest` keeps every credentialed job
  that way. But workflow files are part of the branch: anyone who can push a branch can edit
  them there, and the census cannot see that. The real control is a repository setting: the
  `prod` Environment's **Deployment branches** must be restricted to `main`, and pushes to
  `main` must be restricted to its maintainers.
- **The deploy host is the one whose key was pinned.** The shared deploy action connects only
  to a host whose key is in `SSH_KNOWN_HOSTS`, so it is only as trustworthy as the machine
  that captured that entry with `ssh-keyscan`.
- **The deploy key reaches only this application.** `SSH_USERNAME` is an account that owns
  nothing but this site, and `WISHLIST_PRODUCTION_SSH_KEY` is authorized for it alone. The
  host, not this repository, keeps that true.
- **The web server reads only `public/`.** On the Linux host nginx runs as its own user and
  reaches the account's files through ACLs that `scripts/deploy/grant-web-server-read.sh`
  grants on each release: traversal of the application directory and read access to
  `public/`, refusing any `public/` symlink that leads elsewhere. Private storage and `.env`
  stay unreadable to it only as long as the host grants nothing broader.
- **The deploy action is the code pinned in `deploy.yml`.** It runs with the deploy key, so it
  is pinned to a full commit SHA rather than a tag, and `DeployWorkflowTest` keeps every action in that workflow pinned the same way.
  Moving the pin is a review of the action's diff, not a version bump.
- **Cloud vendor bundles come from `main`.** `scripts/cloud/vendor-bundle.sh` installs a bundle
  only if it matches an immutable Actions artifact from a successful `cloud-vendor.yml` run
  on `main`. Stopping a branch workflow from *writing* the release (as opposed to its asset
  being refused) depends on the repository's "Workflow permissions" setting and rulesets,
  as `cloud-vendor.yml` explains.

## Signed URLs

- **`APP_KEY` stays secret.** The `local` disk sets `serve => true`, so the framework registers
  `GET` and `PUT storage/{path}`, which accept any URL signed with `APP_KEY`. Whoever holds an
  unexpired signed URL can read or write that path; nothing checks the session.
- **The web server bounds upload size.** The signed `PUT storage/{path}` route reads the whole
  request body and writes it to the signed path. The app imposes no size limit and no
  throttle (it is the one entry in `RouteThrottleCensusTest`'s allowlist), so the server's
  request-body limit is the only cap.
- **Presigned S3 URLs are bearer tokens.** `FileStorageService::getSignedUploadUrl()` and
  `getSignedDownloadUrl()` hand out URLs that grant access to anyone holding them until they
  expire. [docs/BLOB_STORAGE.md](docs/BLOB_STORAGE.md) recommends streaming through the app
  instead.

## Requests

- **The client IP is the TCP peer unless a proxy is trusted.** By default nothing is trusted,
  so `$request->ip()`, and every guest rate-limit bucket keyed on it, is the address of
  whatever connects to PHP. Behind Cloudflare, `BHERILA_AUTH_TRUSTED_PROXIES=true` makes the
  auth package trust `X-Forwarded-For` (and `-Proto`) only from Cloudflare's published ranges,
  which `cloudflare-ranges.yml` compares with Cloudflare's list weekly. Behind any other proxy,
  name it in `TRUSTED_PROXIES`: trusting too broadly lets any client choose its own IP.
- **Production serves HTTPS and sets `SESSION_SECURE_COOKIE=true`.** `config/session.php`
  reads the cookie's `secure` flag from that variable and `.env.example` leaves it unset, so
  without it the session cookie is also sent over plain HTTP. Cookies are `http_only` and
  `same_site=lax` by default.

## Identity

Sign-in goes through the identity provider (`bherila/auth-laravel`'s relying-party
controller; [docs/IDENTITY.md](docs/IDENTITY.md)). What that trusts the provider for:

- **The `sub` claim is immutable and unique per provider instance.** Accounts are found by
  (`OAUTH_PROVIDER`, `sub`) and nothing else, so a provider that reused a subject would hand
  one person's account to another. `OAUTH_PROVIDER` is chosen once per provider instance and
  never changed.
- **`email_verified: true` means the provider proved the address.** With
  `BHERILA_AUTH_OAUTH_REQUIRE_VERIFIED_EMAIL=true` (the default here) only such an address
  signs in, and anything the application keys on an address, such as accepting an
  invitation, relies on it. An address never adopts an existing account: a collision is a
  409 until an operator links the two with `oauth:bind-subject`.
- **New REST and MCP grants require the provider’s authentication context.** Wishlist
  checks the account-bound sign-in time, assurance level (`acr`) and method (`amr`)
  before issuing each authorization code, including automatic approval. Password,
  passkey and federated sign-ins qualify, including a password followed by a code.
  A recovery email code alone permits website access only. Sessions missing these
  claims need a new sign-in before connecting an agent. Existing grants keep their
  normal refresh and revocation rules.
- **The provider ends access the application cannot see.** A person the provider disables
  or ungrants keeps an existing session here until `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED`
  is on, after which `RequireActiveProviderSession` ends it on the next request.
- **Accounts confer no authority by existing.** The provider admits whoever it vouches for,
  so a new account gets no role; the first account is not an administrator.

## Inbound mail

- **A reply token is a bearer credential for one conversation lane.** Anyone holding an
  `r-<token>@` address (for example, someone the recipient forwarded the email to) can
  send to it. The pipeline posts only when `From` also matches the token's recipient, and
  holds everything else for the recipient to confirm, but `From` is a header the sender
  writes. The token proves which conversation, not who typed the reply.
- **`MAIL_INBOUND_TRUSTED_AUTHSERV_ID` trusts the mailbox host's header handling.** When it
  is set, `SenderCheck` reads the topmost `Authentication-Results` header carrying that
  authserv-id and requires `dmarc=pass`. That header comes from the raw message, so the check
  is sound only if the receiving host (RFC 8601 §5) removes any incoming
  `Authentication-Results` that claims its authserv-id, or always prepends its own verdict
  above them. On a host that does neither, a sender holding a forwarded token could supply a
  forged `From` and their own `Authentication-Results: <id>; dmarc=pass` and skip the hold.
  Confirm the host's behaviour before setting the variable, by sending a message that
  carries a forged header and reading what arrives. Leave it unset when you cannot.
- **Each source's authentication results are trusted separately.** `SenderCheck` reads
  `MAIL_INBOUND_TRUSTED_AUTHSERV_ID` only in mail from sources without an id of their own,
  and never in Brevo mail: Brevo delivers the headers the sender and earlier hops wrote,
  so a sender could put the mailbox host's `dmarc=pass` there. Once any trusted id is set,
  every source must authenticate, and a source with no trusted id holds every reply.
- **The Brevo inbound token is the webhook's only credential.** Brevo signs nothing and its
  webhooks are account-wide. `VerifyBrevoInboundToken` compares `MAIL_INBOUND_BREVO_TOKEN`
  in constant time before reading the body, and the endpoint is a `404` while it is unset.
  Anyone holding the token can post a message that claims any `From` and any headers, so
  a leaked token reduces Brevo mail to what a reply token alone proves: the reply still
  needs a live `r-<token>` address, and its `From` must match the recipient or it is held.
  With `MAIL_INBOUND_BREVO_TRUSTED_AUTHSERV_ID` set, a token holder could also write Brevo's
  verdict into the posted headers, so rotate a leaked token at once. Prefer the
  `Authorization` header to `?token=`, which lands in access logs, and rotate the token
  (application and webhook together) if it leaks. Items not addressed to an accepted reply
  domain are dropped unrecorded, so other applications' mail on the account is not stored.
- **`MAIL_INBOUND_BREVO_TRUSTED_AUTHSERV_ID` trusts Brevo's MX header handling, which Brevo
  does not document.** Brevo's payload has no SPF, DKIM or DMARC result fields
  (developers.brevo.com/docs/inbound-parse-webhooks); `Headers` is "the complete headers
  list" of the message, which is the sender's and the earlier hops'. The variable is sound
  only if Brevo's MX adds its own `Authentication-Results` with that authserv-id above any
  incoming one, or removes incoming ones claiming it, and the `Headers` list keeps repeated
  headers in order (topmost first). With it set, `dmarc=pass` means: the topmost
  `Authentication-Results` naming Brevo's id says the `From` domain passed DMARC when Brevo's
  MX received the message, so the domain's SPF or DKIM, aligned with `From`, vouched for the
  sending server. It does not prove which person at that domain wrote the reply. Before
  setting it, reply once and decode the stored message
  (`InboundEmail::query()->latest('id')->first()->rawMessage()` in tinker) to find Brevo's
  header; then send a reply that carries a forged
  `Authentication-Results: <that id>; dmarc=pass` from a server the `From` domain does not
  authorize, and confirm the stored copy shows Brevo's own failing verdict above it, or no
  forged copy at all. Leave it unset when you cannot.
- **A legacy reply domain keeps old reply addresses working.** Tokens carry no domain, so a
  domain listed in `MAIL_REPLY_LEGACY_DOMAINS` resolves every unexpired token. That widens
  nothing a token holder can do, but list only domains whose mail still reaches this
  application, and remove each once it has drained.

## The duplicate check (AI)

- **What leaves the site.** A question carries one item's name, notes and link (what every guest
  of the list sees) and one guest's other gifts, by name, notes and id. No names of people, no
  claims, no messages. With the deployment's key it goes to that provider under the deployment's
  account; with a guest's own key or mailbox, to the guest's own provider or client. The site
  trusts the provider's own retention terms for that content.
- **Owners are not told.** The answer becomes a guests-only gift match. The job runs after the
  owner's request and swallows its own errors, so an owner's edit behaves the same whatever
  guests have recorded (`OwnerBlindCensusTest` probes `CheckItemAgainstGifts`).
- **Personal keys are encrypted with `APP_KEY`** (`user_ai_keys`) and never returned; rotating
  `APP_KEY` without re-encrypting makes them unreadable, and the check then falls through to
  the mailbox.
- **Mailbox questions are the giver's alone.** `DuplicateCheckMailboxAccess` admits only the
  mailbox's owner, over an MCP token with `claims:write`, and only while they are still a guest
  of the item's list; it is asked again on every claim, renewal and completion.

## Code mode (MCP `execute_code`)

An agent's JavaScript runs on this server, so its isolation is the security boundary:

- **QuickJS in WebAssembly, in a fresh node process per run** (`QuickJsRunner` in
  `bherila/mcp-laravel-bridge`). The code sees plain ECMAScript, `console` and an `api` object: no
  `require`, modules, `fetch`, timers, filesystem or `process`. Escaping needs a QuickJS or
  WebAssembly engine bug; the outer layers limit what such a bug reaches.
- **The process holds nothing worth taking.** It starts with an empty environment in an empty
  directory, so none of the `.env` secrets, and node's permission model (`--permission`) lets it
  read only the runner file and refuses child processes, workers and native addons. It still has
  node's network stack; the permission model does not cover sockets.
- **Only reads, as the caller.** Each `api.call` comes back to PHP and runs exactly as
  `call_operation` would: an operation this connection may use, read-only, through its own
  route, with its output checked against its schema. Writes stay separate tools for the client
  to confirm, and the owner-blind projections apply to what the code reads.
- **Bounded.** 2 s of sandbox CPU, 10 s wall clock, 64 MB of WebAssembly memory (a fixed
  `WebAssembly.Memory`: QuickJS's own limit counts allocations, not bytes, on this build),
  a 256 KB QuickJS stack, 50 operation calls, 2 MB of read traffic, 200 KB of result and 20 KB of
  console output per run (`config/agent_api.php`). Each run holds one PHP-FPM worker for its duration.
- **Off switch:** `MCP_CODE_EXECUTION_ENABLED=false` unlists the tool; it is also unlisted when
  node is missing.

## Optional provider-administrator owner setup

`WISHLIST_PROVIDER_ADMINISTRATION_ENABLED=true` explicitly trusts active administrators
of the configured identity provider for the administrative owner-setup operations.
The provider must opt this application's static client into the additional native
boolean `provider_administrator` on its authenticated identity-status response.
Authority is bound to the exact configured provider and subject and rechecked per
HTTP request. Missing claims, invalid responses and provider failures deny access.
No local administrator flag or email allowlist is inferred or persisted.

This is an application policy opt-in, distinct from ordinary sign-in or OAuth consent.
The credential still needs `lists:read` or `lists:write`. Administrative operations
are omitted from public OpenAPI, ordinary users' context, tool discovery, operation
search and generated clients. Guessing an administrative tool or REST route does
not bypass its runtime authorization.

The delegated target must be an active account at this provider and an actual owner
of each existing list. Setup can find existing local users and create, read or edit
owned lists and their items. It cannot impersonate arbitrary operations, grant roles,
create provider identities, claim gifts or read family-only conversations. Reads and
write results use the owner projection. Every successful setup write records the
actual administrator, target owner and operation in `list_events` in the same
transaction; an audit failure rolls back the change.

**Deployment settings** (`/admin/settings`, `admin.settings.get`) show the same administrators
the `.env` keys and what they add up to. A value is shown only when its name is a recognised
setting (`_ENABLED`, `_URL`, `_MODEL`, ...) that does not mention a key, secret, password, token
and the like, and the value itself does not look like a credential (a URL with a user or a query,
a long mixed-case alphanumeric run, `base64:`, a PEM block); every other key is reported only as
set or not set (`DeploymentSettings::showable`, tested in `AdminSettingsTest`). The account menu's
link to the page is cached in the session for ten minutes so ordinary page loads do not ask the
provider; the page and the operation ask it on every request.
