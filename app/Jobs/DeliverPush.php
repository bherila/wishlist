<?php

namespace App\Jobs;

use App\Models\PushSubscription;
use App\Push\WebPushTransport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DeliverPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $subscriptionId, public readonly string $payload) {}

    public function handle(WebPushTransport $transport): void
    {
        $subscription = PushSubscription::query()->with('user')->find($this->subscriptionId);
        // An account disabled after the push was queued gets nothing (SendsPush checks it first).
        if ($subscription === null || $subscription->user === null || ! $subscription->user->canLogin()) {
            return;
        }

        if ($transport->send($subscription, $this->payload)) {
            $subscription->forceFill(['last_used_at' => now()])->save();
        } else {
            $subscription->delete();
        }
    }
}
