<?php

namespace App\Domain\Lists\Push;

use App\Models\ItemMessage;
use App\Push\NotificationType;
use App\Push\PushMessage;
use App\Push\PushPayload;

/**
 * A new message in an item conversation. Its text is the message itself, so it may go only to
 * people who may read the message's audience: send it with MessageRecipients and
 * AudiencePushPolicy for that audience.
 */
final readonly class MessagePush implements PushPayload
{
    public function __construct(private ItemMessage $message) {}

    public function toPushMessage(): PushMessage
    {
        $item = $this->message->item;
        $author = $this->message->author?->name;

        return new PushMessage(
            NotificationType::Messages,
            $author === null ? $item->name : $author.' · '.$item->name,
            $this->message->body,
            $item->trashed() ? '/lists/'.$item->list_id : '/lists/'.$item->list_id.'/items/'.$item->id,
            'item-'.$item->id.'-'.$this->message->audience->value,
        );
    }
}
