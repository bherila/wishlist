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
- **Queue mail that people wait for.** `Mail::to(...)->queue(...)`, or `ShouldQueue` on the
  mailable, keeps a slow provider out of the request. The deployed queue worker (a line in the
  host's crontab, paused and resumed by `deploy.yml`) sends it within the minute.
- **Throttle every route that sends mail** with a dedicated named limiter (AGENTS.md, Security
  invariants). Invitations especially: each one emails an address someone else typed.
- **Failover** is a mailer too: point `MAIL_MAILER=failover` at a list such as
  `['brevo', 'smtp']` in `config/mail.php` when one provider's outage should not stop mail.

Invitations to people with no account are sent by the identity provider, not by this
application (docs/IDENTITY.md); the application's own mail is everything after that.

## Thread mail

`App\Mail\ThreadMessageMail` sends one new conversation message to one follower, and
`App\Mail\InvitationMail` the invitation for someone who already has an account. Both
take plain data (`App\Mail\Data\*`), never models, and both queue.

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
  of one item stay separate conversations in every client.
- **Marked automatic.** `Auto-Submitted: auto-generated` and
  `X-Auto-Response-Suppress: All`, so out-of-office replies are not sent back.
- **One-click unsubscribe.** `List-Unsubscribe: <url>` and
  `List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058). The URL is per
  recipient, mutes that item, and must accept a `POST` without a session or CSRF token
  (a signed URL), behind its own limiter.
- **Reply-To** is the recipient's own reply address, issued per email:
  `app(ReplyAddress::class)->issue(new ReplySubject('item', $item->id), $user->id, $audience)->address`.

Send it with `Mail::queue(new ThreadMessageMail($data, $recipient))`: the mailable sets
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
2. **A source** (`Contracts\InboundMailSource`) delivers raw messages. The IMAP driver
   (`Sources\ImapSource`, pure PHP `webklex/php-imap`) reads unseen mail from
   `MAIL_INBOUND_IMAP_MAILBOX` (`MAIL_INBOUND_IMAP_FOLDER` is accepted too) without
   marking it, and after the pipeline has recorded a message moves it to
   `MAIL_INBOUND_IMAP_PROCESSED_FOLDER`. `r-*` mail to the reply domain must reach that
   mailbox (a catch-all or an alias on the hosting account); the reply domain may be the
   root mail domain, with everything else discarded upstream. When `MAIL_FROM_ADDRESS` is
   a no-reply address, the per-recipient Reply-To is the only way to answer, so thread
   mail never goes out without one in production.
   `inbound-mail:poll` runs every minute from the scheduler with `withoutOverlapping`.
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
      normalising, and, when `MAIL_INBOUND_TRUSTED_AUTHSERV_ID` is set, the mailbox
      host's own `Authentication-Results` must say `dmarc=pass`. Otherwise the message is
      **held**, and `Contracts\HeldReplyNotifier` tells the bound address (never the
      `From` address); the recipient's confirmation calls `releaseHeld()`, which claims the
      row with one conditional UPDATE (held → processing), so two confirmations post once. Set
      `MAIL_INBOUND_TRUSTED_AUTHSERV_ID` only for a host that strips or overrides incoming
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

`Sources\BrevoInboundSource` and `Sources\SesInboundSource` are stubs that implement the
interface and throw. Both providers push rather than wait to be polled, so a real driver
is a webhook route plus the same pipeline:

1. Verify the provider's signature (or a secret in the URL compared in constant time)
   before reading anything, bound the body size, and answer quickly.
2. Build an `InboundMessage` from the raw MIME (Brevo's raw message, or for SES the S3
   object the receipt rule wrote), with the provider's message id as the source id.
3. Queue `InboundPipeline::process()`. Dedupe makes the provider's retries harmless.
4. Give the route its own limiter, and add it to the throttle census allowlist only if
   the sender retries on 429.
