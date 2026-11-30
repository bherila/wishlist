<?php

namespace App\Support\InboundMail;

/**
 * Is this message machine-generated (an out-of-office, a vacation reply, a bounce or a
 * delivery report) rather than typed by a person? Such a message is dropped, never
 * posted: posting it would put "I'm away until Monday" in a family conversation, and
 * answering it is how mail loops start.
 *
 * Deliberately narrow about bulk markers: `Precedence: bulk` alone does not count,
 * because some clients and relays stamp it on mail a person typed.
 */
final class AutoReplyDetector
{
    /** The reason the message is automated, or null when it looks typed. */
    public function reason(InboundMessage $message): ?string
    {
        // RFC 3834: anything other than an explicit `no` means generated.
        $autoSubmitted = $message->header('Auto-Submitted');
        if ($autoSubmitted !== null && strtolower($autoSubmitted) !== 'no') {
            return 'auto-submitted';
        }

        foreach (['X-Autoreply', 'X-Autorespond', 'X-Auto-Reply'] as $name) {
            if ($message->header($name) !== null) {
                return strtolower($name);
            }
        }

        $precedence = strtolower((string) $message->header('Precedence'));
        if (in_array($precedence, ['auto_reply', 'junk'], true)) {
            return 'precedence';
        }

        // RFC 5321 §4.5.5: a null reverse path marks a notification (a bounce).
        foreach ($message->headers('Return-Path') as $returnPath) {
            if (trim($returnPath, " \t") === '<>' || trim($returnPath) === '') {
                return 'null-return-path';
            }
        }

        // A delivery status notification or disposition report (RFC 6522).
        $contentType = strtolower((string) $message->header('Content-Type'));
        if (str_starts_with($contentType, 'multipart/report')) {
            return 'multipart-report';
        }

        $from = (string) $message->fromAddress();
        if (preg_match('/^(mailer-daemon|postmaster)@/i', $from) === 1) {
            return 'mailer-daemon';
        }

        return null;
    }

    public function isAutomated(InboundMessage $message): bool
    {
        return $this->reason($message) !== null;
    }
}
