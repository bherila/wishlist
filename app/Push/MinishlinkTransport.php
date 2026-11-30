<?php

namespace App\Push;

use App\Models\PushSubscription;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

final class MinishlinkTransport implements WebPushTransport
{
    public function send(PushSubscription $subscription, string $payload): bool
    {
        $client = new WebPush(['VAPID' => [
            'subject' => (string) config('webpush.vapid.subject'),
            'publicKey' => (string) config('webpush.vapid.public_key'),
            'privateKey' => (string) config('webpush.vapid.private_key'),
        ]], ['TTL' => (int) config('webpush.ttl')]);

        $report = $client->sendOneNotification(Subscription::create([
            'endpoint' => $subscription->endpoint,
            'publicKey' => $subscription->p256dh_key,
            'authToken' => $subscription->auth_token,
            'contentEncoding' => $subscription->content_encoding,
        ]), $payload);

        return ! $report->isSubscriptionExpired();
    }
}
