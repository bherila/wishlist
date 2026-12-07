<?php

namespace App\Support\InboundMail\Contracts;

use App\Support\InboundMail\InboundMessage;

/**
 * Where inbound replies come from. The IMAP driver polls a mailbox; a webhook driver
 * (Brevo inbound parsing) is instead fed by its controller, is marked PushInboundSource
 * so the poll skips it, and implements only the parts that apply (docs/MAIL.md).
 */
interface InboundMailSource
{
    /** A short stable name, stored as `inbound_emails.source` and part of the dedupe key. */
    public function name(): string;

    /**
     * Up to $limit messages not yet processed, oldest first.
     *
     * @return iterable<InboundMessage>
     */
    public function fetch(int $limit): iterable;

    /**
     * The pipeline has recorded this message (whatever the outcome); the source must not
     * hand it over again. The IMAP driver moves it to the processed folder.
     */
    public function markProcessed(InboundMessage $message): void;

    /** Release connections; called once after a poll. */
    public function close(): void;
}
