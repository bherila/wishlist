<?php

/*
 * Reply-by-email (docs/MAIL.md, "Receiving replies"). Outbound thread mail carries a
 * per-recipient `r-<token>@<reply domain>` Reply-To; the poller reads replies from one
 * mailbox and hands each accepted one to App\Support\InboundMail\Contracts\ReplyHandler.
 */
return [
    // The domain of every reply address. Unset means thread mail goes out without a
    // Reply-To token, and nothing inbound resolves.
    'reply_domain' => env('MAIL_REPLY_DOMAIN'),

    // Earlier reply domains, comma-separated. Replies to addresses issued there still
    // resolve (tokens are stored without their domain); nothing new is issued on them.
    // Keep one listed while mail to it can still arrive, then remove it (docs/MAIL.md,
    // "Moving the reply domain").
    'legacy_reply_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MAIL_REPLY_LEGACY_DOMAINS', '')),
    ), fn (string $domain): bool => $domain !== '')),

    // The domain in thread Message-IDs and the thread root (`t.<hash>@<domain>`). Unset, it
    // follows the reply domain. When the reply domain moves, set this to the old one so the
    // thread root stays the same and existing conversations keep threading.
    'message_id_domain' => env('MAIL_MESSAGE_ID_DOMAIN'),

    // Where replies come from: imap (the scheduler polls a mailbox), brevo (Brevo's
    // inbound parsing pushes to a webhook, and the poll does nothing), or null. ses is a
    // documented stub. MAIL_INBOUND_DRIVER is accepted as an older spelling. The Brevo
    // webhook answers whenever MAIL_INBOUND_BREVO_TOKEN is set, whatever this says, so a
    // mailbox can keep draining by IMAP while new replies arrive through Brevo.
    'driver' => env('MAIL_INBOUND_SOURCE', env('MAIL_INBOUND_DRIVER', 'imap')),

    'imap' => [
        'host' => env('MAIL_INBOUND_IMAP_HOST'),
        'port' => (int) env('MAIL_INBOUND_IMAP_PORT', 993),
        // ssl, tls (STARTTLS) or notls. Never notls outside a local test server.
        'encryption' => env('MAIL_INBOUND_IMAP_ENCRYPTION', 'ssl'),
        'validate_cert' => (bool) env('MAIL_INBOUND_IMAP_VALIDATE_CERT', true),
        'username' => env('MAIL_INBOUND_IMAP_USERNAME'),
        'password' => env('MAIL_INBOUND_IMAP_PASSWORD'),
        // The mailbox (IMAP folder) replies arrive in. MAIL_INBOUND_IMAP_FOLDER is accepted
        // as an older spelling.
        'folder' => env('MAIL_INBOUND_IMAP_MAILBOX', env('MAIL_INBOUND_IMAP_FOLDER', 'INBOX')),
        'processed_folder' => env('MAIL_INBOUND_IMAP_PROCESSED_FOLDER', 'Processed'),
        'timeout' => (int) env('MAIL_INBOUND_IMAP_TIMEOUT', 30),
    ],

    // Messages read per poll.
    'batch_size' => (int) env('MAIL_INBOUND_BATCH_SIZE', 50),

    // Raw messages are kept this long, then dropped; the dedupe row stays for
    // `row_retention_days`.
    'raw_retention_days' => (int) env('MAIL_INBOUND_RAW_RETENTION_DAYS', 30),
    'row_retention_days' => (int) env('MAIL_INBOUND_ROW_RETENTION_DAYS', 180),

    // Largest raw message accepted, in bytes. A bigger one is recorded and dropped.
    'max_raw_bytes' => (int) env('MAIL_INBOUND_MAX_RAW_BYTES', 10 * 1024 * 1024),

    // Longest reply text posted, in characters (matches item_messages.body).
    'max_reply_length' => 5000,

    // Days a reply token stays usable after the email that carried it.
    'token_ttl_days' => (int) env('MAIL_REPLY_TOKEN_TTL_DAYS', 180),

    // When set, the mailbox host's own Authentication-Results header (with this
    // authserv-id) must report dmarc=pass, or the reply is held like a From mismatch.
    // It applies to every source except those with their own entry below (Brevo), and
    // once any trusted id is set, every source must authenticate.
    'trusted_authserv_id' => env('MAIL_INBOUND_TRUSTED_AUTHSERV_ID'),

    // Brevo inbound parsing (docs/MAIL.md, "Brevo inbound parsing").
    'brevo' => [
        // The webhook's shared secret. Unset, POST /api/inbound-mail/brevo answers 404.
        'token' => env('MAIL_INBOUND_BREVO_TOKEN'),

        // Largest webhook body read, in bytes; a bigger one is refused with 413. Brevo's
        // JSON carries the text and HTML bodies and headers, never attachment content.
        'max_request_bytes' => (int) env('MAIL_INBOUND_BREVO_MAX_REQUEST_BYTES', 12 * 1024 * 1024),

        // The authserv-id of an Authentication-Results header Brevo's own MX adds to the
        // headers it delivers, trusted only after the forged-header test in SECURITY.md.
        // Brevo documents no such header; leave this unset until you have seen it.
        'trusted_authserv_id' => env('MAIL_INBOUND_BREVO_TRUSTED_AUTHSERV_ID'),
    ],
];
