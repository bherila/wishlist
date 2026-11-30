<?php

namespace App\Support\InboundMail;

use App\Models\ReplyToken;
use App\Support\Mail\Audience;
use Carbon\CarbonInterface;
use LogicException;

/**
 * The `r-<token>@<reply domain>` address a thread email carries, and its credential.
 *
 * The token is 26 random lowercase base32 characters (130 bits): lowercase so no mail
 * system's case folding can break it, and base32 so it survives any local-part rules.
 * Only its sha256 is stored. One token is issued per outgoing email and recipient; each
 * names exactly one (subject, recipient user, audience) lane, expires, and can be
 * revoked alone, for a recipient (a member removed from a list), or for a subject.
 *
 * The token proves which conversation a reply belongs to. It is not authorization:
 * the handler that posts the reply re-checks that the person may still write there.
 */
final class ReplyAddress
{
    public const PREFIX = 'r-';

    public const TOKEN_LENGTH = 26;

    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    public function issue(ReplySubject $subject, int $recipientUserId, Audience $audience, ?CarbonInterface $expiresAt = null): IssuedReplyAddress
    {
        $domain = self::domain();
        if ($domain === null) {
            throw new LogicException('MAIL_REPLY_DOMAIN is not set, so no reply address can be issued.');
        }

        $token = self::randomToken();
        $row = ReplyToken::query()->create([
            'token_hash' => self::hash($token),
            'subject_type' => $subject->type,
            'subject_id' => $subject->id,
            'recipient_user_id' => $recipientUserId,
            'audience' => $audience,
            'expires_at' => $expiresAt ?? now()->addDays(max(1, (int) config('inbound-mail.token_ttl_days', 180))),
        ]);

        return new IssuedReplyAddress($row->id, $token, self::PREFIX.$token.'@'.$domain);
    }

    /**
     * The usable token row named by any of these addresses, or null. An address on
     * another domain, a malformed token, an unknown, revoked or expired one all
     * resolve to null.
     *
     * @param  iterable<string>  $addresses
     */
    public function resolve(iterable $addresses): ?ReplyToken
    {
        foreach ($addresses as $address) {
            $token = self::tokenFrom($address);
            if ($token === null) {
                continue;
            }

            $row = ReplyToken::query()->where('token_hash', self::hash($token))->first();
            if ($row !== null && $row->isUsable()) {
                return $row;
            }
        }

        return null;
    }

    /**
     * True when any of these addresses carries a token-shaped reply address for our domain.
     *
     * @param  iterable<string>  $addresses
     */
    public function addressedToUs(iterable $addresses): bool
    {
        foreach ($addresses as $address) {
            if (self::tokenFrom($address) !== null) {
                return true;
            }
        }

        return false;
    }

    public function revoke(ReplyToken $token): void
    {
        if ($token->revoked_at === null) {
            $token->forceFill(['revoked_at' => now()])->save();
        }
    }

    /** Revoke every live token a recipient holds, optionally only for one subject. Returns the count. */
    public function revokeForRecipient(int $recipientUserId, ?ReplySubject $subject = null): int
    {
        $query = ReplyToken::query()
            ->where('recipient_user_id', $recipientUserId)
            ->whereNull('revoked_at');

        if ($subject !== null) {
            $query->where('subject_type', $subject->type)->where('subject_id', $subject->id);
        }

        return $query->update(['revoked_at' => now()]);
    }

    /** Revoke every live token for a subject (it was deleted). Returns the count. */
    public function revokeForSubject(ReplySubject $subject): int
    {
        return ReplyToken::query()
            ->where('subject_type', $subject->type)
            ->where('subject_id', $subject->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    public static function domain(): ?string
    {
        $domain = config('inbound-mail.reply_domain');

        return is_string($domain) && trim($domain) !== '' ? strtolower(trim($domain)) : null;
    }

    /** The token in an `r-<token>@<reply domain>` address, lower-cased, or null. */
    public static function tokenFrom(string $address): ?string
    {
        $domain = self::domain();
        if ($domain === null) {
            return null;
        }

        $pattern = '/^'.preg_quote(self::PREFIX, '/').'(['.self::ALPHABET.']{'.self::TOKEN_LENGTH.'})@'.preg_quote($domain, '/').'$/i';

        return preg_match($pattern, trim($address, " \t<>"), $match) === 1 ? strtolower($match[1]) : null;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', strtolower($token));
    }

    private static function randomToken(): string
    {
        $token = '';
        for ($i = 0; $i < self::TOKEN_LENGTH; $i++) {
            $token .= self::ALPHABET[random_int(0, 31)];
        }

        return $token;
    }
}
