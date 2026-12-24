<?php

namespace App\Domain\Lists\Mail;

use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\StillMayRead;
use App\Mail\Data\HeldReplyData;
use App\Mail\HeldReplyMail;
use App\Mail\Outbound;
use App\Models\InboundEmail;
use App\Models\ReplyToken;
use App\Models\User;
use App\Support\InboundMail\Contracts\HeldReplyNotifier;
use App\Support\InboundMail\ReplySubject;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;

/**
 * Emails the bound recipient (never the From address) a signed, expiring link to a page where
 * they can read the held reply and post it. Rate limited per recipient, so a stranger who
 * learned a reply address cannot flood its owner's inbox; past the limit the reply stays held
 * until it expires.
 */
final class EmailHeldReplyNotifier implements HeldReplyNotifier
{
    /** Notices one recipient may get per hour. */
    public const PER_RECIPIENT_PER_HOUR = 5;

    /** Days the confirm link works; a held reply's raw copy is pruned after 30 (docs/MAIL.md). */
    public const LINK_TTL_DAYS = 7;

    public function notify(InboundEmail $held, ReplyToken $token, string $boundAddress): void
    {
        $key = 'held-reply-notice:'.$token->recipient_user_id;
        if (RateLimiter::tooManyAttempts($key, self::PER_RECIPIENT_PER_HOUR)) {
            Log::notice('inbound-mail: held-reply notice rate limited', ['inbound_email_id' => $held->id]);

            return;
        }
        RateLimiter::hit($key, 3600);

        $item = ListThreads::item(new ReplySubject($token->subject_type, $token->subject_id));
        $recipient = User::query()->find($token->recipient_user_id);
        if ($item === null || $recipient === null) {
            return;
        }

        $expiresAt = now()->addDays(self::LINK_TTL_DAYS);

        Outbound::send((new HeldReplyMail(new HeldReplyData(
            recipientEmail: $boundAddress,
            recipientName: (string) $recipient->name,
            itemName: $item->name,
            listTitle: $item->list->title,
            fromAddress: (string) ($held->from_address ?? 'an unknown address'),
            confirmUrl: url(URL::temporarySignedRoute('mail.held-replies.show', $expiresAt, ['inboundEmail' => $held->id], absolute: false)),
            expiresLabel: $expiresAt->format('F j'),
        )))->through([StillMayRead::of($recipient, $item->list, MessageAudience::Everyone)]));
    }
}
