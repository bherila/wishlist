<?php

namespace App\Support\InboundMail;

use Carbon\CarbonImmutable;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\Header\HeaderConsts;
use ZBateson\MailMimeParser\IMessage;
use ZBateson\MailMimeParser\MailMimeParser;

/**
 * One inbound message, normalized from whichever source delivered it.
 *
 * Every source hands the pipeline the raw RFC 5322 message plus its own stable id for
 * it; everything else here is parsed from the raw bytes, so no driver can disagree
 * with another about what a header says.
 */
final class InboundMessage
{
    private ?IMessage $parsed = null;

    /**
     * @param  string  $source  the driver's name (`imap`, `brevo`, `ses`)
     * @param  string  $sourceId  the driver's own stable id for this message (≤191 chars)
     * @param  string  $raw  the full raw message
     */
    public function __construct(
        public readonly string $source,
        public readonly string $sourceId,
        public readonly string $raw,
        public readonly ?CarbonImmutable $receivedAt = null,
    ) {}

    public function mime(): IMessage
    {
        return $this->parsed ??= (new MailMimeParser)->parse($this->raw, false);
    }

    /** The Message-ID without angle brackets, or null when the message has none. */
    public function messageId(): ?string
    {
        $value = $this->mime()->getHeaderValue(HeaderConsts::MESSAGE_ID);
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value, " \t<>");

        return $value === '' ? null : mb_substr($value, 0, 255);
    }

    /** The first From address, trimmed and lower-cased, or null. */
    public function fromAddress(): ?string
    {
        $addresses = $this->addresses(HeaderConsts::FROM);

        return $addresses[0] ?? null;
    }

    /**
     * Every address the message was delivered to: To, Cc, and the delivery headers a
     * mailbox host adds (Delivered-To, X-Original-To, Envelope-To), lower-cased.
     *
     * @return list<string>
     */
    public function recipientAddresses(): array
    {
        $found = [];
        foreach ([HeaderConsts::TO, HeaderConsts::CC] as $name) {
            array_push($found, ...$this->addresses($name));
        }

        foreach (['Delivered-To', 'X-Original-To', 'Envelope-To'] as $name) {
            foreach ($this->mime()->getAllHeadersByName($name) as $header) {
                foreach (preg_split('/[\s,]+/', trim($header->getRawValue(), " \t<>")) ?: [] as $address) {
                    $address = strtolower(trim($address, " \t<>"));
                    if ($address !== '') {
                        $found[] = $address;
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    public function subject(): ?string
    {
        $subject = $this->mime()->getSubject();

        return is_string($subject) ? mb_substr($subject, 0, 255) : null;
    }

    /** The first value of a header, or null when it is absent or blank. */
    public function header(string $name): ?string
    {
        $value = $this->mime()->getHeader($name)?->getRawValue();
        if ($value === null || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /**
     * Every raw value of a header, in the order they appear (topmost first).
     *
     * @return list<string>
     */
    public function headers(string $name): array
    {
        $values = [];
        foreach ($this->mime()->getAllHeadersByName($name) as $header) {
            $values[] = $header->getRawValue();
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function addresses(string $headerName): array
    {
        $found = [];
        foreach ($this->mime()->getAllHeadersByName($headerName) as $header) {
            if (! $header instanceof AddressHeader) {
                continue;
            }
            foreach ($header->getAddresses() as $address) {
                $email = strtolower(trim($address->getEmail()));
                if ($email !== '') {
                    $found[] = $email;
                }
            }
        }

        return $found;
    }
}
