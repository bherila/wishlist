<?php

namespace App\Support\InboundMail\Brevo;

/**
 * One entry of a Brevo inbound-parsing webhook's `items` array, turned into what the
 * pipeline reads: its recipients, a stable id, and an RFC 5322 message.
 *
 * Brevo posts parsed JSON, not the raw message, and documents no endpoint that returns
 * the raw MIME (`GET /v3/inbound/events/{uuid}` is metadata only). So the message is
 * rebuilt here from the documented fields (developers.brevo.com/docs/inbound-parse-webhooks):
 *
 *  - `Headers`, "the complete headers list" (a string per header, or a list of strings
 *    for a repeated one, topmost first), copied through, except the MIME structure
 *    headers (Brevo's `Content-Type` has lost its boundary), the identity headers
 *    written below from the structured fields, and delivery headers (`Delivered-To` and
 *    the like) an earlier hop wrote;
 *  - `Delivered-To` for each `Recipients` entry: the RCPT TO addresses Brevo's MX
 *    accepted, so a Bcc'd reply address still resolves;
 *  - `From`, `To`, `Cc`, `ReplyTo`, `Subject`, `SentAtDate`, `MessageId`, `InReplyTo`;
 *  - a multipart/alternative body of `RawTextBody` and `RawHtmlBody` (or
 *    `ExtractedMarkdownMessage` when neither is present), base64 so any text survives;
 *    multipart/report instead when the original was a delivery or disposition report.
 *
 * Every value is untrusted: header names must be RFC 5322 field names, and CR, LF and
 * NUL are removed from every value, so nothing in the payload can start a header or
 * the body. Nothing Brevo sends is treated as an authentication verdict here; the
 * sender check reads only Authentication-Results headers carrying the authserv-id
 * configured for Brevo (SECURITY.md, "Inbound mail").
 */
final class BrevoInboundItem
{
    /** Headers of the original message not copied: rebuilt below, or describing a body that is not. */
    private const NOT_COPIED = [
        'from', 'sender', 'to', 'cc', 'bcc', 'reply-to', 'subject', 'date', 'message-id', 'in-reply-to',
        'mime-version', 'content-type', 'content-transfer-encoding', 'content-disposition', 'content-id',
        'content-description', 'content-length', 'delivered-to', 'x-original-to', 'envelope-to',
    ];

    /** Most header lines copied from `Headers`, and most values of one repeated header. */
    private const MAX_HEADER_LINES = 500;

    private const MAX_VALUES_PER_HEADER = 100;

    /** Most addresses read from each of To, Cc and Recipients. */
    private const MAX_ADDRESSES = 100;

    /**
     * @param  array<mixed>  $item
     */
    private function __construct(private readonly array $item) {}

    /**
     * @param  array<mixed>  $item
     */
    public static function from(array $item): self
    {
        return new self($item);
    }

    /**
     * Every address the message was sent or delivered to (To, Cc and the RCPT TO
     * `Recipients`), lower-cased.
     *
     * @return list<string>
     */
    public function recipientAddresses(): array
    {
        $found = [];
        foreach (['To', 'Cc', 'Recipients'] as $field) {
            foreach ($this->mailboxes($field) as [$address]) {
                $found[] = strtolower($address);
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Brevo's own id for the message, stable across its retries: the first recipient UUID,
     * else a digest of the Message-ID, else a digest of the item.
     */
    public function sourceId(): string
    {
        $uuids = [];
        foreach (is_array($this->item['Uuid'] ?? null) ? $this->item['Uuid'] : [] as $uuid) {
            if (is_string($uuid) && trim($uuid) !== '') {
                $uuids[] = strtolower(trim($uuid));
            }
        }
        if ($uuids !== []) {
            sort($uuids);

            return 'uuid:'.mb_substr($uuids[0], 0, 120);
        }

        $messageId = $this->string('MessageId');
        if ($messageId !== null) {
            return 'mid:'.hash('sha256', strtolower(trim($messageId, " \t<>")));
        }

        return 'item:'.hash('sha256', (string) json_encode($this->item));
    }

    /** The rebuilt RFC 5322 message, CRLF line endings. */
    public function rawMessage(): string
    {
        $lines = [];
        foreach ($this->mailboxes('Recipients') as [$address]) {
            $lines[] = 'Delivered-To: '.$address;
        }

        array_push($lines, ...$this->copiedHeaders());

        $from = $this->mailboxes('From');
        if ($from !== []) {
            $lines[] = 'From: '.self::mailbox(...$from[0]);
        }
        foreach (['To' => 'To', 'Cc' => 'Cc', 'ReplyTo' => 'Reply-To'] as $field => $header) {
            $mailboxes = $this->mailboxes($field);
            if ($mailboxes !== []) {
                $lines[] = $header.': '.implode(', ', array_map(fn (array $m): string => self::mailbox(...$m), $mailboxes));
            }
        }
        $subject = $this->string('Subject');
        if ($subject !== null) {
            $lines[] = 'Subject: '.self::encoded(self::clean($subject), 'Subject: ');
        }
        foreach (['SentAtDate' => 'Date', 'MessageId' => 'Message-ID', 'InReplyTo' => 'In-Reply-To'] as $field => $header) {
            $value = $this->string($field);
            if ($value !== null && self::clean($value) !== '') {
                $lines[] = $header.': '.mb_substr(self::clean($value), 0, 998);
            }
        }

        return implode("\r\n", [...$lines, ...$this->body()])."\r\n";
    }

    /**
     * Header lines copied from `Headers`, in the order given.
     *
     * @return list<string>
     */
    private function copiedHeaders(): array
    {
        $headers = $this->item['Headers'] ?? null;
        if (! is_array($headers)) {
            return [];
        }

        $lines = [];
        foreach ($headers as $name => $values) {
            if (! is_string($name) || preg_match('/^[!-9;-~]{1,76}$/', $name) !== 1 || in_array(strtolower($name), self::NOT_COPIED, true)) {
                continue;
            }
            $values = is_array($values) ? array_slice($values, 0, self::MAX_VALUES_PER_HEADER) : [$values];
            foreach ($values as $value) {
                if (! is_string($value) || count($lines) >= self::MAX_HEADER_LINES) {
                    continue;
                }
                $lines[] = $name.': '.self::clean($value);
            }
        }

        return $lines;
    }

    /**
     * The MIME headers and body: text and HTML as multipart/alternative, base64.
     *
     * @return list<string>
     */
    private function body(): array
    {
        $parts = [];
        $text = $this->string('RawTextBody');
        $html = $this->string('RawHtmlBody');
        if ($text === null && $html === null) {
            $text = $this->string('ExtractedMarkdownMessage');
        }
        if ($text !== null) {
            $parts[] = ['text/plain', $text];
        }
        if ($html !== null) {
            $parts[] = ['text/html', $html];
        }
        if ($parts === []) {
            $parts[] = ['text/plain', ''];
        }

        // A delivery or disposition report keeps its type, which is how AutoReplyDetector
        // recognises one sent without Auto-Submitted (RFC 6522, RFC 8098 section 9).
        $container = $this->isReport() ? 'multipart/report' : 'multipart/alternative';
        $boundary = '=_brevo_'.substr(hash('sha256', $text.'|'.$html), 0, 32);
        $lines = ['MIME-Version: 1.0', 'Content-Type: '.$container.'; boundary="'.$boundary.'"', ''];
        foreach ($parts as [$type, $content]) {
            $lines[] = '--'.$boundary;
            $lines[] = 'Content-Type: '.$type.'; charset=UTF-8';
            $lines[] = 'Content-Transfer-Encoding: base64';
            $lines[] = '';
            $lines[] = rtrim(chunk_split(base64_encode($content), 76, "\r\n"), "\r\n");
        }
        $lines[] = '--'.$boundary.'--';

        return $lines;
    }

    /** Whether the original message's Content-Type, in `Headers`, was multipart/report. */
    private function isReport(): bool
    {
        $headers = $this->item['Headers'] ?? null;
        if (! is_array($headers)) {
            return false;
        }
        foreach ($headers as $name => $values) {
            if (! is_string($name) || strtolower($name) !== 'content-type') {
                continue;
            }
            foreach (is_array($values) ? array_slice($values, 0, self::MAX_VALUES_PER_HEADER) : [$values] as $value) {
                if (is_string($value) && str_starts_with(strtolower(ltrim($value)), 'multipart/report')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The mailboxes in a field: a Mailbox object, a list of them, or (as the documented
     * sample shows for `Recipients`) a list of plain address strings.
     *
     * @return list<array{0: string, 1: ?string}>
     */
    private function mailboxes(string $field): array
    {
        $value = $this->item[$field] ?? null;
        if (! is_array($value)) {
            return [];
        }
        if (! array_is_list($value)) {
            $value = [$value];
        }

        $found = [];
        foreach (array_slice($value, 0, self::MAX_ADDRESSES) as $entry) {
            $address = is_string($entry) ? $entry : (is_array($entry) && is_string($entry['Address'] ?? null) ? $entry['Address'] : null);
            $address = $address === null ? '' : self::address($address);
            if ($address === '') {
                continue;
            }
            $name = is_array($entry) && is_string($entry['Name'] ?? null) ? mb_substr(self::clean($entry['Name']), 0, 200) : null;
            $found[] = [$address, $name === '' ? null : $name];
        }

        return $found;
    }

    /**
     * A string field, or null when it is missing or blank. The request reaches here without
     * Laravel's global trimming (bootstrap/app.php), so a blank `MessageId` must not become
     * one digest shared by every message that has none, nor a blank body hide the fallback.
     */
    private function string(string $field): ?string
    {
        $value = $this->item[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** An address with nothing that could end it or the header early. */
    private static function address(string $address): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x20<>,;:"()\\\\\[\]]/', '', $address), 0, 320);
    }

    private static function mailbox(string $address, ?string $name = null): string
    {
        return $name === null ? '<'.$address.'>' : self::phrase($name).' <'.$address.'>';
    }

    /** A display name: a quoted string when it is printable ASCII, else an RFC 2047 encoded word. */
    private static function phrase(string $name): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $name) === 1) {
            return '"'.addcslashes($name, '"\\').'"';
        }

        return '=?UTF-8?B?'.base64_encode($name).'?=';
    }

    private static function encoded(string $value, string $prefix): string
    {
        return preg_match('/^[\x20-\x7E]*$/', $value) === 1
            ? $value
            : mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n", strlen($prefix));
    }

    /** One header line's worth of value: no CR, LF or NUL, so it cannot start another header. */
    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/[\r\n\x00]+/', ' ', $value));
    }
}
