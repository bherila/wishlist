<?php

namespace App\Support\InboundMail;

use App\Models\ReplyToken;
use App\Support\InboundMail\Contracts\ReplyParticipants;

/**
 * Does the reply come from the person its token was issued to?
 *
 * The token is the credential; the From check is the second factor that catches a
 * forwarded email being answered by someone else. A mismatch is held for the bound
 * recipient to confirm, never attributed to them silently and never posted as the
 * From address.
 *
 * From is a header anyone can write. When a trusted authserv-id is configured, the
 * topmost Authentication-Results header carrying it (the receiving host's own verdict,
 * RFC 8601) must also report `dmarc=pass`. That is sound only on a host that strips
 * incoming headers claiming its authserv-id or prepends its own above them
 * (SECURITY.md, "Inbound mail").
 *
 * Trust is per source, because each source's headers were written by a different
 * receiving host. `MAIL_INBOUND_TRUSTED_AUTHSERV_ID` names the mailbox host's id and
 * applies to every source without an entry of its own; a source listed in
 * `$sourceAuthservIds` (Brevo) is judged only by its own entry, so a sender cannot pass
 * by forging the mailbox host's header in mail delivered some other way. Once any id is
 * configured, authentication is required for every source: a source with no trusted id
 * of its own then holds every reply as unauthenticated rather than skipping the check.
 */
final class SenderCheck
{
    /**
     * @param  array<string, ?string>  $sourceAuthservIds  source name => the authserv-id trusted in its messages (null: none)
     */
    public function __construct(
        private readonly ReplyParticipants $participants,
        private readonly ?string $trustedAuthservId = null,
        private readonly array $sourceAuthservIds = [],
    ) {}

    public function verdict(InboundMessage $message, ReplyToken $token): SenderVerdict
    {
        $bound = $this->boundAddress($token);
        if ($bound === null) {
            return SenderVerdict::RecipientGone;
        }

        $from = $message->fromAddress();
        if ($from === null || ! hash_equals($bound, $from)) {
            return SenderVerdict::HoldFromMismatch;
        }

        if ($this->requiresAuthentication()) {
            $authservId = $this->authservIdFor($message->source);
            if ($authservId === null || ! $this->dmarcPassed($message, $authservId)) {
                return SenderVerdict::HoldUnauthenticated;
            }
        }

        return SenderVerdict::Accept;
    }

    public function boundAddress(ReplyToken $token): ?string
    {
        $email = $this->participants->emailFor($token->recipient_user_id);

        return $email === null || trim($email) === '' ? null : strtolower(trim($email));
    }

    private function requiresAuthentication(): bool
    {
        if ($this->trustedAuthservId !== null) {
            return true;
        }

        foreach ($this->sourceAuthservIds as $id) {
            if ($id !== null) {
                return true;
            }
        }

        return false;
    }

    private function authservIdFor(string $source): ?string
    {
        return array_key_exists($source, $this->sourceAuthservIds)
            ? $this->sourceAuthservIds[$source]
            : $this->trustedAuthservId;
    }

    private function dmarcPassed(InboundMessage $message, string $trustedAuthservId): bool
    {
        foreach ($message->headers('Authentication-Results') as $value) {
            $value = preg_replace('/\s+/', ' ', $value) ?? $value;
            $authservId = strtolower(trim(explode(';', $value, 2)[0]));
            // The authserv-id may carry a version: "mx.example.test 1".
            $authservId = explode(' ', $authservId)[0];
            if ($authservId !== strtolower($trustedAuthservId)) {
                continue;
            }

            return preg_match('/;\s*dmarc=pass\b/i', $value) === 1;
        }

        return false;
    }
}
