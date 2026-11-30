<?php

namespace App\Support\InboundMail\Contracts;

use App\Models\InboundEmail;
use App\Models\ReplyToken;

/**
 * Tells the bound recipient that a reply sent with their reply address, from another
 * address, is waiting for them to confirm it. The application binds one that emails a
 * confirm link to the bound address (never to the From address), behind a per-recipient
 * rate limit; confirming calls InboundPipeline::releaseHeld().
 */
interface HeldReplyNotifier
{
    public function notify(InboundEmail $held, ReplyToken $token, string $boundAddress): void;
}
