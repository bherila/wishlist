<?php

namespace App\Support\InboundMail;

use App\Models\InboundEmail;
use App\Models\ReplyToken;
use App\Support\InboundMail\Contracts\HeldReplyNotifier;
use Illuminate\Support\Facades\Log;

/** The default notifier until the confirm page exists: logs the hold, without addresses. */
final class LoggingHeldReplyNotifier implements HeldReplyNotifier
{
    public function notify(InboundEmail $held, ReplyToken $token, string $boundAddress): void
    {
        Log::notice('inbound-mail: reply held for sender confirmation', [
            'inbound_email_id' => $held->id,
            'reply_token_id' => $token->id,
            'reason' => $held->status_reason,
        ]);
    }
}
