<?php

namespace App\Push;

use App\Models\User;

/**
 * The caller's statement of who may see this message. SendsPush drops every recipient the
 * policy refuses, so a mistake in building the recipient list fails closed. The domain
 * implements it with ListViewer (an owner is refused for claim and guests-lane content).
 */
interface PushRecipientPolicy
{
    public function mayReceive(User $recipient, PushMessage $message): bool;
}
