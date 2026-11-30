<?php

namespace App\Support\InboundMail\Contracts;

use App\Support\InboundMail\AcceptedReply;

/**
 * Posts an accepted email reply. The application binds this to the same domain action
 * the web composer uses ("post a message in this audience"), so an emailed reply gets
 * exactly the web's validation, authorization and notifications.
 *
 * Throw to refuse (the person may no longer post there, the subject is gone): the
 * pipeline records the message as failed with the exception's class, and never posts
 * it twice. `$reply->messageId` is unique per message and belongs in
 * `item_messages.email_message_id`.
 */
interface ReplyHandler
{
    public function handle(AcceptedReply $reply): void;
}
