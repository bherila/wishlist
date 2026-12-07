<?php

namespace App\Support\InboundMail\Sources;

use App\Support\InboundMail\Brevo\BrevoInboundItem;
use App\Support\InboundMail\Contracts\InboundMailSource;
use App\Support\InboundMail\Contracts\PushInboundSource;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\ReplyAddress;
use Carbon\CarbonImmutable;

/**
 * Inbound mail from Brevo's inbound parsing webhook (docs/MAIL.md, "Brevo inbound
 * parsing"). A push source: BrevoInboundWebhookController authenticates the request and
 * hands each item to message(), then to the pipeline. There is nothing to poll.
 */
final class BrevoInboundSource implements InboundMailSource, PushInboundSource
{
    public function __construct(
        private readonly ReplyAddress $replyAddress,
    ) {}

    public function name(): string
    {
        return 'brevo';
    }

    /**
     * The pipeline's message for one webhook item, or null when it is not addressed to a
     * reply address of ours. A Brevo webhook is account-wide and delivers every inbound
     * domain on the account, so other applications' mail arrives here too; it is never
     * recorded.
     *
     * @param  array<mixed>  $item
     */
    public function message(array $item): ?InboundMessage
    {
        $parsed = BrevoInboundItem::from($item);
        if (! $this->replyAddress->addressedToUs($parsed->recipientAddresses())) {
            return null;
        }

        return new InboundMessage($this->name(), $parsed->sourceId(), $parsed->rawMessage(), CarbonImmutable::now());
    }

    public function fetch(int $limit): iterable
    {
        return [];
    }

    public function markProcessed(InboundMessage $message): void {}

    public function close(): void {}
}
