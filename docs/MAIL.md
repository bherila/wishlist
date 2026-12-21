# Mail

The application sends mail for invitations, notifications and anything else it promises
people. Sending is pluggable: `MAIL_MAILER` picks one of the mailers in `config/mail.php`, and
nothing in application code names a provider.

## Choosing a sender

| `MAIL_MAILER` | Use it for | Settings |
|---|---|---|
| `log` | Development. Messages go to the log, nothing is sent. | none |
| `array` | Tests (`.env.testing`). | none |
| `smtp` | The hosting account's own mail server, or any SMTP relay. | `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`, `MAIL_PASSWORD` |
| `brevo` | Brevo's HTTP API (`symfony/brevo-mailer`, registered in `App\Mail\MailTransports`). | `BREVO_API_KEY` |
| `mailerr` | A self-hosted [mailerr](https://github.com/bherila/mailerr) server's HTTP API (`App\Mail\MailerrTransport`). | `MAILERR_URL` (`https://`, except for a server on the same machine), `MAILERR_API_KEY` |
| `ses` | Amazon SES through its v2 API, using the AWS SDK the application already has for S3. | `SES_ACCESS_KEY_ID`, `SES_SECRET_ACCESS_KEY`, `SES_REGION`, each falling back to the `AWS_*` key |

Every sender also needs `MAIL_FROM_ADDRESS` (and `MAIL_FROM_NAME`) on a domain it is allowed
to send for. `deploy.yml` refuses to deploy without `MAIL_MAILER` and `MAIL_FROM_ADDRESS`.

- **An HTTP API sender (Brevo, SES) over SMTP** where the host allows outbound HTTPS but
  throttles or blocks outbound SMTP, which shared hosting often does.
- **Authenticate the sending domain** before the first real message: SPF and DKIM records for
  the provider, and a DMARC policy. Unauthenticated mail from a new domain lands in spam, and
  invitations that never arrive look like a broken application.
- **Give the sender its own credential.** For SES, an IAM user limited to `ses:SendEmail` and
  `ses:SendRawEmail` (`SES_*`), rather than the S3 user. For Brevo, an API key used by this
  application alone, so it can be revoked without touching anything else.
- **Send through `App\Mail\Outbound::send()`**, never `Mail::` directly (a test enforces it).
  A mailer marked `queues_delivery` in `config/mail.php` (Brevo, mailerr) is handed each message at
  once, because the provider queues and retries delivery itself; a refusal or outage falls
  back to the queue, so mail is delayed, not lost. Any other mailer is queued, which keeps a
  slow server out of the request; the deployed queue worker (a line in the host's crontab,
  paused and resumed by `deploy.yml`) sends it within the minute.
- **mailerr sends a message once** even if its answer is lost and the application asks again:
  the transport's idempotency key comes from the `Message-ID` and the recipients. Mail without
  a fixed `Message-ID` gets a new one when the queue builds it again, so there a duplicate is
  still possible, as with any provider.
- **Throttle every route that sends mail** with a dedicated named limiter (AGENTS.md, Security
  invariants). Invitations especially: each one emails an address someone else typed.
- **Failover** is a mailer too: point `MAIL_MAILER=failover` at a list such as
  `['brevo', 'smtp']` in `config/mail.php` when one provider's outage should not stop mail.

Invitations to people with no account are sent by the identity provider, not by this
application (docs/IDENTITY.md); the application's own mail is everything after that.

## Thread mail

`App\Mail\ThreadMessageMail` sends one new conversation message to one follower, and
`App\Mail\InvitationMail` the invitation for someone who already has an account. Both
take plain data (`App\Mail\Data\*`), never models, and both go out through `Outbound`.

- **Who gets it** is `App\Mail\Recipients\RecipientPolicy`, computed at send time:
  followers who may see the message's audience, minus the author, muted followers,
  removed members and anyone who turned the email off. **An owner never receives a
  `guests` message.** The domain supplies the followers through `FollowerDirectory`;
  the policy applies the rules, so the directory does not have to.
- **The mailable is the second lock.** `ThreadMessageMail` throws if a `guests` message
  is addressed to an owner-side recipient. For an owner-side recipient it drops the
  guest-only detail and the `guests` history when it is constructed, so neither the
  rendered mail nor its view data holds them. Both mailables are probed by the
  owner-blind census (`tests/Support/OwnerSurfaces/Registrations/MailSurfaces.php`).
  `InvitationData::$inviteeIsOwner` selects co-owner copy that says nothing about what
  guests do.
- **Threading.** Each message has `Message-ID: <m.<message id>@<domain>>`, and
  `In-Reply-To`/`References` name a stable root per (item, audience), so the two lanes
  of one item stay separate conversations in every client. `<domain>` is
  `MAIL_MESSAGE_ID_DOMAIN` when set, else the reply domain: pin it before moving the reply
  domain, or every thread root changes and conversations split ("Moving the reply domain").
- **Marked automatic.** `Auto-Submitted: auto-generated` and
  `X-Auto-Response-Suppress: All`, so out-of-office replies are not sent back.
- **One-click unsubscribe.** `List-Unsubscribe: <url>` and
  `List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058). The URL is per
  recipient, mutes that item, and must accept a `POST` without a session or CSRF token
  (a signed URL), behind its own limiter.
- **Reply-To** is the recipient's own reply address, issued per email:
  `app(ReplyAddress::class)->issue(new ReplySubject('item', $item->id), $user->id, $audience)->address`.

Send it with `Outbound::send(new ThreadMessageMail($data, $recipient))`: the mailable sets
its own To, so do not also call `Mail::to()`. `App\Listeners\Lists\SendMessageNotifications`
does this for every posted message (docs/DOMAIN.md, "Events"); `App\Domain\Lists\Mail\ThreadMessages`
builds the data and each recipient's links.

The unsubscribe URL is `URL::signedRoute('mail.unsubscribe.show', [item, user])`:
`GET /mail/unsubscribe/{item}/{user}` shows a button (a scanner following the link changes
nothing), and `POST` to the same URL mutes the item for that person. The POST is exempt from
CSRF because a mail client's one-click request carries no token; the signature is the
credential. Both carry `throttle:mail-unsubscribe`.

## Receiving replies

People answer a thread email by replying to it. The pieces live in
`App\Support\InboundMail`, and none of them depends on the domain's models.

1. **The reply address** is `r-<token>@<MAIL_REPLY_DOMAIN>`. The token is 26 random
   lowercase base32 characters (130 bits); only its sha256 is stored, in `reply_tokens`,
   with the lane it names: subject type and id, recipient user, audience. A token
   expires (`MAIL_REPLY_TOKEN_TTL_DAYS`, 180 by default) and is revoked alone, per
   recipient (`revokeForRecipient()`: call it when a member is removed) or per subject
   (`revokeForSubject()`: when an item is deleted). Never put a record id or an
   address in the token.
2. **A source** (`Contracts\InboundMailSource`) delivers raw messages.
   `MAIL_INBOUND_SOURCE` picks it: `imap` (the default), `brevo` ("Brevo inbound
   parsing", below), or `null`; `MAIL_INBOUND_DRIVER` is still read as an older spelling.
   The IMAP driver
   (`Sources\ImapSource`, pure PHP `webklex/php-imap`) reads unseen mail from
   `MAIL_INBOUND_IMAP_MAILBOX` (`MAIL_INBOUND_IMAP_FOLDER` is accepted too) without
   marking it, and after the pipeline has recorded a message moves it to
   `MAIL_INBOUND_IMAP_PROCESSED_FOLDER`. `r-*` mail to the reply domain must reach that
   mailbox (a catch-all or an alias on the hosting account); the reply domain may be the
   root mail domain, with everything else discarded upstream. When `MAIL_FROM_ADDRESS` is
   a no-reply address, the per-recipient Reply-To is the only way to answer, so thread
   mail never goes out without one in production.
   `inbound-mail:poll` runs every minute from the scheduler with `withoutOverlapping`; for
   a push source (`Contracts\PushInboundSource`, Brevo) it does nothing.
3. **The pipeline** (`InboundPipeline`), in order:
   1. dedupe on (source, source id) and on Message-ID, recording the message in
      `inbound_emails` with the raw message. A row still `processing` after five minutes
      (`STALE_PROCESSING_SECONDS`) was left by a worker that died: the next delivery of the
      message resumes it rather than dropping it as a duplicate, and the handler's
      idempotency per Message-ID keeps a reply posted just before the crash from posting
      twice;
   2. drop auto-replies and bounces (`AutoReplyDetector`: `Auto-Submitted` other than
      `no`, `X-Autoreply`/`X-Autorespond`, `Precedence: auto_reply|junk`, a null
      `Return-Path`, `multipart/report`, mailer-daemon senders);
   3. resolve the token from To, Cc and the delivery headers;
   4. check the sender (`SenderCheck`): `From` must be the token's recipient after
      normalising, and, when a trusted authserv-id is configured, the receiving host's own
      `Authentication-Results` must say `dmarc=pass`. The id is per source:
      `MAIL_INBOUND_TRUSTED_AUTHSERV_ID` is the mailbox host's, for IMAP;
      `MAIL_INBOUND_BREVO_TRUSTED_AUTHSERV_ID` is Brevo's, and the mailbox host's never
      applies to Brevo mail. Once either is set every source must pass, so a source with
      no trusted id of its own holds every reply. Otherwise the message is
      **held**, and `Contracts\HeldReplyNotifier` tells the bound address (never the
      `From` address); the recipient's confirmation calls `releaseHeld()`, which claims the
      row with one conditional UPDATE (held → processing), so two confirmations post once. Set
      a trusted authserv-id only for a host that strips or overrides incoming
      `Authentication-Results` claiming its id (SECURITY.md, "Inbound mail");
   5. extract the reply (`ReplyTextExtractor`): text/plain first, then HTML converted to
      text, cut at the quoted history and signature the common clients write (Gmail and
      Apple "On … wrote:", Outlook's From/Sent block and `divRplyFwdMsg`, `>` quoting,
      `-- `, "Sent from my …"), capped at 5,000 characters;
   6. hand it to `Contracts\ReplyHandler` as an `AcceptedReply`, in the audience of the
      email it answers, or `everyone` when the author is owner-side.
4. **Treat it as untrusted input.** The handler must be the same domain action the web
   composer uses, with the same validation, bounds and authorization: the token proves
   which conversation, not that the person may still write to it. A handler that throws
   records the message as failed; it is never posted twice.
5. **Retention.** `inbound-mail:prune` (daily) drops raw messages after
   `MAIL_INBOUND_RAW_RETENTION_DAYS` (30; a held message expires with its raw copy),
   dedupe rows after `MAIL_INBOUND_ROW_RETENTION_DAYS` (180), and dead tokens after that.

### Brevo inbound parsing

Brevo receives mail for a reply subdomain and POSTs each message to the application as
JSON ([inbound parsing](https://developers.brevo.com/docs/inbound-parse-webhooks)).
`POST /api/inbound-mail/brevo` (`BrevoInboundWebhookController`) takes it:

1. `throttle:inbound-mail-brevo` (60 a minute per address), then
   `VerifyBrevoInboundToken`, before the body is validated: `404` while
   `MAIL_INBOUND_BREVO_TOKEN` is unset, `401` unless the request carries it as
   `Authorization: Bearer <token>` or `?token=<token>` (constant-time compare), `413` over
   `MAIL_INBOUND_BREVO_MAX_REQUEST_BYTES` (12 MiB). Brevo signs nothing, so the token is the
   only credential. Laravel decodes a JSON body once when it captures the request (within
   the web server's and PHP's limits); the global `TrimStrings` and
   `ConvertEmptyStringsToNull`, which would walk it before this guard, skip this path.
2. `BrevoInboundRequest` bounds the payload: at most 50 `items`, each field typed and
   sized. A malformed payload answers `422`.
3. Each item not addressed to an `r-<token>` address on an accepted reply domain (To, Cc
   or Brevo's RCPT TO `Recipients`) is **ignored and not recorded**. A Brevo webhook is
   account-wide, so other applications' inbound mail on the same account can arrive here.
4. `Brevo\BrevoInboundItem` rebuilds an RFC 5322 message. Brevo sends parsed fields, not
   the raw message, and documents no endpoint that returns it
   (`GET /v3/inbound/events/{uuid}` is delivery metadata only). Payload fields used:
   `Uuid`, `MessageId`, `InReplyTo`, `From`, `To`, `Cc`, `ReplyTo`, `Recipients`,
   `SentAtDate`, `Subject`, `RawTextBody`, `RawHtmlBody`, `ExtractedMarkdownMessage` (only
   when both bodies are missing) and `Headers`. `Attachments`, `SpamScore` and
   `ExtractedMarkdownSignature` are not used.
5. The pipeline runs synchronously, with source `brevo` and source id `uuid:<Brevo's
   recipient UUID>` (else a digest of the Message-ID), so a retried delivery is a
   duplicate on either key.

**Answers and retries.** Brevo's
[retry mechanism](https://developers.brevo.com/docs/retry-mechanism) resends a webhook
10 minutes, 1, 2 and 8 hours after the first attempt, but only when the answer is `429` or
none: any other `4xx` and every `5xx` discard it. So every recorded outcome, a duplicate
included, answers `200` with a summary (`{"statuses": {...}, "ignored": n, "failed": 0}`),
and a failure before the pipeline could record a message (the database is unavailable)
answers `429` with `Retry-After: 600`. A message still failing after the last retry is
lost; Brevo's `GET /v3/inbound/events` lists what it received (30-day window) and each
event's `webhookFailed`/`webhookDelivered` log.

**Setting it up.** None of this is done by a deploy; the operator does it once.

1. Pick a receiving subdomain that is not the sending domain (Brevo requires that), for
   example `reply.example.test`, and give it two MX records:
   `10 inbound1.sendinblue.com.` and `20 inbound2.sendinblue.com.` Nothing else should
   receive mail there.
2. Add and verify the domain in Brevo (the inbound guide requires a verified domain).
3. Generate the token (`openssl rand -hex 32`) and set `MAIL_INBOUND_BREVO_TOKEN` in the
   application's environment. Until it is set the endpoint is a `404`.
4. Create the webhook (`POST https://api.brevo.com/v3/webhooks`,
   [reference](https://developers.brevo.com/reference/create-webhook)), with an API key
   for the Brevo account:

   ```bash
   curl -sS -X POST https://api.brevo.com/v3/webhooks \
     -H "api-key: $BREVO_ACCOUNT_API_KEY" -H 'content-type: application/json' \
     -d '{
       "type": "inbound",
       "events": ["inboundEmailProcessed"],
       "url": "https://app.example.test/api/inbound-mail/brevo",
       "domain": "reply.example.test",
       "description": "Wishlist reply-by-email",
       "headers": [{"key": "Authorization", "value": "Bearer <MAIL_INBOUND_BREVO_TOKEN>"}]
     }'
   ```

   The reference documents `headers` as custom headers sent with the webhook; it does not
   say the inbound type honours them. If the first test reply shows `webhookFailed` and
   the application logged a `401`, delete the webhook and create it again with
   `"url": "https://app.example.test/api/inbound-mail/brevo?token=<token>"` and no
   `headers`. The query string ends up in access logs, so prefer the header. Brevo's `auth`
   object (`type`, `token`) has no documented semantics; do not rely on it.
5. Follow "Moving the reply domain" below, then reply to a thread email and check that the
   newest `inbound_emails` row has source `brevo` and status `posted`.
6. Decide the sender check (SECURITY.md, "Inbound mail"). Brevo documents no SPF, DKIM or
   DMARC result fields, only the message's own `Headers`. If `MAIL_INBOUND_TRUSTED_AUTHSERV_ID`
   is set for the mailbox host, every Brevo reply is held until either
   `MAIL_INBOUND_BREVO_TRUSTED_AUTHSERV_ID` is set (only after the forged-header test in
   SECURITY.md shows Brevo adds and protects its own `Authentication-Results`) or the
   mailbox host's id is removed, accepting the `From` match alone.

**Limits.** The stored raw message is a reconstruction, not what the sender's server sent:
headers as Brevo reported them (without the original MIME structure), the text and HTML
bodies re-encoded, no attachments. Only reply text is posted (5,000 characters, like any
reply), so attachments are dropped as they are for IMAP. A request over the size limit is
refused and Brevo discards it; a rebuilt message over `MAIL_INBOUND_MAX_RAW_BYTES` is recorded
and dropped. Brevo does not document its request timeout or whether `batched` applies to
inbound webhooks.

### Moving the reply domain

A reply token is stored as its hash with no domain, so an address issued on an old reply
domain keeps naming its lane wherever the mail is delivered. `MAIL_REPLY_LEGACY_DOMAINS`
(comma-separated) lists old domains whose addresses still resolve; new addresses are issued
only on `MAIL_REPLY_DOMAIN`. To move from a mailbox polled by IMAP on `example.test` to Brevo
on `reply.example.test`:

1. Set up Brevo (above, steps 1 to 4). The webhook answers whenever its token is set,
   whatever `MAIL_INBOUND_SOURCE` says.
2. In one deploy: `MAIL_REPLY_DOMAIN=reply.example.test`,
   `MAIL_REPLY_LEGACY_DOMAINS=example.test`, `MAIL_MESSAGE_ID_DOMAIN=example.test` (the old
   reply domain, so thread roots do not change), and keep `MAIL_INBOUND_SOURCE=imap` with the
   mailbox settings. New thread mail carries `@reply.example.test` addresses and replies to
   it arrive through Brevo; replies to older mail still reach the mailbox and the poll.
3. When the mailbox has stopped receiving replies (no new `inbound_emails` rows with source
   `imap` for a few weeks; every old token expires after `MAIL_REPLY_TOKEN_TTL_DAYS`, 180 by
   default), set `MAIL_INBOUND_SOURCE=brevo` (the poll becomes a no-op), clear
   `MAIL_REPLY_LEGACY_DOMAINS` and retire the mailbox's `r-*` catch-all. Keep
   `MAIL_MESSAGE_ID_DOMAIN`: changing it splits every thread again.

To roll back, swap the two domains (`MAIL_REPLY_DOMAIN` back to the old one, the new one in
`MAIL_REPLY_LEGACY_DOMAINS`) and keep the webhook token until Brevo stops delivering.

### Binding the domain

`App\Providers\InboundMailServiceProvider` binds safe defaults with `bindIf`;
`App\Providers\ListNotificationsServiceProvider` binds the domain's adapters
(`App\Domain\Lists\Mail`) in its `register()`:

| Interface | Default | The domain binds |
|---|---|---|
| `Support\InboundMail\Contracts\ReplyHandler` | `LoggingReplyHandler` (logs, posts nothing) | `PostEmailedReply`: calls `PostMessage`; a no-op for a message it already posted (a resumed delivery) |
| `Support\InboundMail\Contracts\ReplyParticipants` | `UserReplyParticipants` (`users.email`; nobody owner-side) | `ListReplyParticipants`: owner-side means `ListViewer` says owner of the item's list; a disabled account has no bound address |
| `Support\InboundMail\Contracts\HeldReplyNotifier` | `LoggingHeldReplyNotifier` | `EmailHeldReplyNotifier`: `HeldReplyMail` to the bound address with a signed link valid 7 days, at most 5 per recipient per hour |
| `Mail\Recipients\FollowerDirectory` | `NoFollowers` | `ListFollowerDirectory`: `item_followers` + `list_members` + `notification_preferences` |

The same provider revokes an item's reply addresses when it is deleted (`Item::deleted`), and
`App\Listeners\Lists\RevokeRemovedMemberReplyTokens` revokes a removed member's addresses for
that list, synchronously.

**Confirming a held reply.** The link opens `GET /mail/held-replies/{id}` (`signed`,
`throttle:held-replies`, no session), which shows the reply and changes nothing, so a mail
scanner that follows links cannot post it. Its button POSTs to the same signed URL with the
page's CSRF token, and `InboundPipeline::releaseHeld()` posts it at most once. The id is
looked up after the signature check, so an unsigned request cannot tell which ids exist.

A `PostMessage` adapter is a few lines:

```php
final class PostEmailedReply implements ReplyHandler
{
    public function __construct(private readonly PostMessage $postMessage) {}

    public function handle(AcceptedReply $reply): void
    {
        $item = Item::query()->findOrFail($reply->subject->id);   // throws → recorded as failed
        $author = User::query()->findOrFail($reply->authorUserId);

        ($this->postMessage)($author, $item, $reply->body,
            audience: MessageAudience::from($reply->audience->value),
            source: MessageSource::Email,
            emailMessageId: $reply->messageId,                       // item_messages.email_message_id
        );
    }
}
```

`PostMessage` re-runs `ListViewer` (a removed member gets a 404-equivalent refusal) and
forces `everyone` for an owner, exactly as it does for the web.

### Other inbound sources

`Sources\SesInboundSource` is a stub that implements the interface and throws. SES pushes
rather than waits to be polled, so a real driver is a webhook route plus the same pipeline,
built like the Brevo one:

1. Verify the provider's signature (or a shared secret compared in constant time) before
   reading anything, and bound the body size.
2. Build an `InboundMessage` from the raw MIME (for SES, the S3 object the receipt rule
   wrote), with the provider's message id as the source id.
3. Run `InboundPipeline::process()`, and answer with whatever status makes the provider
   retry when it throws. Dedupe makes the retries harmless.
4. Mark the source `Contracts\PushInboundSource` so the poll skips it, give its
   `Authentication-Results` trust its own entry in `SenderCheck`, and give the route its
   own limiter.
