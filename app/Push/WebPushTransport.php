<?php

namespace App\Push;

use App\Models\PushSubscription;

interface WebPushTransport
{
    /** Returns false when the push service says the subscription is gone (404/410). */
    public function send(PushSubscription $subscription, string $payload): bool;
}
