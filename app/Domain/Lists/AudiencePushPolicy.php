<?php

namespace App\Domain\Lists;

use App\Models\User;
use App\Models\WishList;
use App\Push\PushMessage;
use App\Push\PushRecipientPolicy;

/**
 * The push recipient policy for anything on a list: only members who may read the audience.
 * Use `guests` for claims, releases and guests-lane messages (owners are refused), `everyone`
 * for owner-visible content. Pass it to SendsPush::toUsers() alongside MessageRecipients.
 */
final readonly class AudiencePushPolicy implements PushRecipientPolicy
{
    public function __construct(private WishList $list, private MessageAudience $audience) {}

    public function mayReceive(User $recipient, PushMessage $message): bool
    {
        return ListViewer::for($recipient, $this->list)->canRead($this->audience);
    }

    public function whenDelivered(User $recipient): array
    {
        return [StillMayRead::of($recipient, $this->list, $this->audience)];
    }
}
