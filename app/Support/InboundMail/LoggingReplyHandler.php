<?php

namespace App\Support\InboundMail;

use App\Support\InboundMail\Contracts\ReplyHandler;
use Illuminate\Support\Facades\Log;

/**
 * The default handler until the domain binds its PostMessage action: records that a
 * reply was accepted, without its body or any address.
 */
final class LoggingReplyHandler implements ReplyHandler
{
    public function handle(AcceptedReply $reply): void
    {
        Log::info('inbound-mail: accepted reply (no handler bound)', [
            'subject' => $reply->subject->key(),
            'author_user_id' => $reply->authorUserId,
            'audience' => $reply->audience->value,
            'inbound_email_id' => $reply->inboundEmailId,
            'length' => mb_strlen($reply->body),
        ]);
    }
}
