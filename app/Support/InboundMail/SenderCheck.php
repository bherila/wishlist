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
 * From is a header anyone can write. When `inbound-mail.trusted_authserv_id` is set,
 * the topmost Authentication-Results header carrying that authserv-id (the mailbox
 * host's own verdict, RFC 8601) must also report `dmarc=pass`. That is sound only on a
 * host that strips incoming headers claiming its authserv-id or prepends its own above
 * them (SECURITY.md, "Inbound mail").
 */
final class SenderCheck
{
    public function __construct(
        private readonly ReplyParticipants $participants,
        private readonly ?string $trustedAuthservId = null,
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

        if ($this->trustedAuthservId !== null && ! $this->dmarcPassed($message)) {
            return SenderVerdict::HoldUnauthenticated;
        }

        return SenderVerdict::Accept;
    }

    public function boundAddress(ReplyToken $token): ?string
    {
        $email = $this->participants->emailFor($token->recipient_user_id);

        return $email === null || trim($email) === '' ? null : strtolower(trim($email));
    }

    private function dmarcPassed(InboundMessage $message): bool
    {
        foreach ($message->headers('Authentication-Results') as $value) {
            $value = preg_replace('/\s+/', ' ', $value) ?? $value;
            $authservId = strtolower(trim(explode(';', $value, 2)[0]));
            // The authserv-id may carry a version: "mx.example.test 1".
            $authservId = explode(' ', $authservId)[0];
            if ($authservId !== strtolower((string) $this->trustedAuthservId)) {
                continue;
            }

            return preg_match('/;\s*dmarc=pass\b/i', $value) === 1;
        }

        return false;
    }
}
