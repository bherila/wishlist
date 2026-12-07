<?php

namespace App\Support\InboundMail\Sources;

use App\Support\InboundMail\Contracts\InboundMailSource;
use App\Support\InboundMail\InboundMessage;

/** No inbound mail (MAIL_INBOUND_SOURCE=null, or IMAP not configured). */
final class NullSource implements InboundMailSource
{
    public function name(): string
    {
        return 'null';
    }

    public function fetch(int $limit): iterable
    {
        return [];
    }

    public function markProcessed(InboundMessage $message): void {}

    public function close(): void {}
}
