<?php

namespace App\Support\InboundMail;

/**
 * The new part of a reply, as plain text.
 *
 * Prefers the text/plain part and falls back to the HTML part converted to text. Then
 * cuts the quoted history and the signature at the first marker the common clients
 * write (Gmail and Apple Mail "On … wrote:", Outlook's "From:/Sent:" block and
 * "-----Original Message-----" or underscore rule, `>` quoting, the `-- ` delimiter and
 * "Sent from my …" footers), and caps the length. The result is untrusted plain text;
 * render it escaped, never as HTML.
 */
final class ReplyTextExtractor
{
    /** Characters of a body considered at all; a reply is never this long, and it bounds the regexes. */
    private const MAX_SCAN = 200_000;

    public function __construct(
        private readonly int $maxLength = 5000,
    ) {}

    public function extract(InboundMessage $message): ?string
    {
        $mime = $message->mime();
        $text = $mime->getTextContent();

        if ($text === null || trim($text) === '') {
            $html = $mime->getHtmlContent();
            $text = $html === null ? null : self::htmlToText($html);
        }

        return $text === null ? null : $this->stripQuoted($text);
    }

    public function stripQuoted(string $body): ?string
    {
        $body = str_replace(["\r\n", "\r"], "\n", mb_substr($body, 0, self::MAX_SCAN));
        // Control characters other than tab and newline have no place in a message.
        $body = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body) ?? '';
        $lines = explode("\n", $body);

        $kept = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            $trimmed = trim($line);

            if ($line === '-- ' || $trimmed === '--' || $trimmed === '—') {
                break;
            }
            if (str_starts_with($trimmed, '>')) {
                continue;
            }
            if (self::isQuoteHeader($lines, $i)) {
                break;
            }
            if (preg_match('/^-{2,}\s*(Original Message|Forwarded message)\s*-{2,}$/i', $trimmed) === 1) {
                break;
            }
            if (preg_match('/^_{10,}$/', $trimmed) === 1) {
                break;
            }
            if ($kept !== [] && preg_match('/^\*?From:\*?\s+\S/i', $trimmed) === 1 && self::looksLikeHeaderBlock($lines, $i)) {
                break;
            }
            if (preg_match('/^(Sent from my \w[\w\s]*|Sent from (Outlook|Mail|Yahoo Mail)\b.*|Get Outlook for (iOS|Android).*)$/i', $trimmed) === 1) {
                break;
            }

            $kept[] = rtrim($line);
        }

        $text = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept)) ?? '');
        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, $this->maxLength);
    }

    public static function htmlToText(string $html): string
    {
        $html = mb_substr($html, 0, self::MAX_SCAN);
        // Drop the quoted history the clients mark up, before it becomes text.
        $html = preg_replace([
            '#<head\b.*?</head>#is',
            '#<(script|style)\b.*?</\1>#is',
            '#<div[^>]*class="[^"]*gmail_quote[^"]*".*$#is',
            '#<blockquote\b.*$#is',
            '#<div[^>]*id="(divRplyFwdMsg|appendonsend)".*$#is',
            '#<hr\b[^>]*>.*$#is',
        ], '', $html) ?? $html;

        $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</(p|div|li|tr|h[1-6])\s*>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        return preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
    }

    /**
     * "On <date>, <name> wrote:" on one line or wrapped over up to three (Gmail wraps
     * long ones), in English; also "<name> wrote:" alone.
     *
     * @param  list<string>  $lines
     */
    private static function isQuoteHeader(array $lines, int $i): bool
    {
        $trimmed = trim($lines[$i]);
        if (preg_match('/^On\s.+\swrote:$/i', $trimmed) === 1) {
            return true;
        }
        if (preg_match('/^On\s/i', $trimmed) === 1) {
            $joined = $trimmed;
            for ($j = $i + 1; $j < min($i + 3, count($lines)); $j++) {
                $joined .= ' '.trim($lines[$j]);
                if (preg_match('/wrote:$/i', $joined) === 1) {
                    return true;
                }
            }
        }

        return preg_match('/^.{1,120}\swrote:$/i', $trimmed) === 1
            && isset($lines[$i + 1])
            && (trim($lines[$i + 1]) === '' || str_starts_with(trim($lines[$i + 1]), '>'));
    }

    /**
     * An Outlook header block: a From: line followed within four lines by Sent:/Date:
     * and To:/Subject:.
     *
     * @param  list<string>  $lines
     */
    private static function looksLikeHeaderBlock(array $lines, int $i): bool
    {
        $window = implode("\n", array_slice($lines, $i, 5));

        return preg_match('/^\*?(Sent|Date):/im', $window) === 1
            && preg_match('/^\*?(To|Subject):/im', $window) === 1;
    }
}
