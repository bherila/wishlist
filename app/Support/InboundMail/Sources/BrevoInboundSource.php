<?php

namespace App\Support\InboundMail\Sources;

use App\Support\InboundMail\Contracts\InboundMailSource;
use App\Support\InboundMail\InboundMessage;
use LogicException;

/**
 * Stub: inbound mail from Brevo's inbound parsing webhook.
 *
 * A push source rather than a poll: a webhook route verifies the provider's signature
 * (or a URL secret compared in constant time) before reading anything, bounds the body,
 * builds an InboundMessage from the raw MIME with the provider's message id as the
 * source id, and queues InboundPipeline::process(). fetch() then has nothing to do.
 * See docs/MAIL.md, "Other inbound sources".
 */
final class BrevoInboundSource implements InboundMailSource
{
    public function name(): string
    {
        return 'brevo';
    }

    public function fetch(int $limit): iterable
    {
        throw new LogicException('The brevo inbound source is not implemented yet (docs/MAIL.md).');
    }

    public function markProcessed(InboundMessage $message): void {}

    public function close(): void {}
}
