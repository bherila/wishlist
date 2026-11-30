<?php

namespace App\Domain\Lists\Push;

use App\Models\User;
use App\Models\WishList;
use App\Push\NotificationType;
use App\Push\PushMessage;
use App\Push\PushPayload;

/** "{Inviter} invited you to {list}", to an invitee who already has an account here. */
final readonly class InvitationPush implements PushPayload
{
    public function __construct(private WishList $list, private User $inviter) {}

    public function toPushMessage(): PushMessage
    {
        return new PushMessage(
            NotificationType::Invitations,
            $this->inviter->name.' invited you to '.$this->list->title,
            'Open the list to see what\'s on it.',
            '/lists/'.$this->list->id,
            'invite-'.$this->list->id,
        );
    }
}
