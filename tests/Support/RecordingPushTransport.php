<?php

namespace Tests\Support;

use App\Models\PushSubscription;
use App\Models\User;
use App\Push\WebPushTransport;
use Illuminate\Contracts\Foundation\Application;

/** A push service that records every delivery instead of sending it. */
final class RecordingPushTransport implements WebPushTransport
{
    /** @var list<array{user_id: int, payload: array<string, mixed>}> */
    public array $sent = [];

    /** Configure VAPID, bind this transport, and give each user one device. */
    public static function install(Application $app, User ...$users): self
    {
        config([
            'webpush.vapid.subject' => 'mailto:push@example.test',
            'webpush.vapid.public_key' => 'test-public-key',
            'webpush.vapid.private_key' => 'test-private-key',
        ]);
        $transport = new self;
        $app->instance(WebPushTransport::class, $transport);
        foreach ($users as $user) {
            $endpoint = 'https://push.example.test/device-'.$user->id;
            PushSubscription::query()->firstOrCreate(['endpoint_hash' => PushSubscription::hashEndpoint($endpoint)], [
                'user_id' => $user->id, 'endpoint' => $endpoint, 'p256dh_key' => 'k', 'auth_token' => 'a',
            ]);
        }

        return $transport;
    }

    public function send(PushSubscription $subscription, string $payload): bool
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        $this->sent[] = ['user_id' => $subscription->user_id, 'payload' => $decoded];

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function to(User $user): array
    {
        return array_values(array_map(
            fn (array $delivery): array => $delivery['payload'],
            array_filter($this->sent, fn (array $delivery): bool => $delivery['user_id'] === $user->id),
        ));
    }
}
