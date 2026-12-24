<?php

namespace Tests\Feature\Push;

use App\Jobs\DeliverPush;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Push\NotificationType;
use App\Push\PushMessage;
use App\Push\PushRecipientPolicy;
use App\Push\SendsPush;
use App\Push\WebPushTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SendsPushTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{user: int, payload: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'webpush.vapid.subject' => 'mailto:test@example.test',
            'webpush.vapid.public_key' => 'pub',
            'webpush.vapid.private_key' => 'priv',
            'queue.default' => 'sync',
        ]);
        $this->sent = [];
        $this->app->instance(WebPushTransport::class, new class($this) implements WebPushTransport
        {
            public function __construct(private SendsPushTest $test) {}

            public function send(PushSubscription $subscription, string $payload): bool
            {
                $this->test->record($subscription->user_id, $payload);

                return $subscription->endpoint !== 'https://push.example.test/gone';
            }
        });
    }

    public function record(int $user, string $payload): void
    {
        $this->sent[] = ['user' => $user, 'payload' => $payload];
    }

    private function userWithDevice(string $endpoint = 'https://push.example.test/e'): User
    {
        $user = User::factory()->create();
        PushSubscription::query()->create([
            'user_id' => $user->id, 'endpoint' => $endpoint.$user->id,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint.$user->id),
            'p256dh_key' => 'k', 'auth_token' => 'a',
        ]);

        return $user;
    }

    private function message(): PushMessage
    {
        return new PushMessage(NotificationType::Messages, 'Jack - Dutch oven', 'Count me in', '/lists/1');
    }

    /** The audience rule is the caller's: this policy stands in for ListViewer. */
    private function policy(User ...$allowed): PushRecipientPolicy
    {
        $ids = array_values(array_map(fn (User $u): int => $u->id, $allowed));

        return new class($ids) implements PushRecipientPolicy
        {
            /** @param list<int> $ids */
            public function __construct(private array $ids) {}

            public function mayReceive(User $recipient, PushMessage $message): bool
            {
                return in_array($recipient->id, $this->ids, true);
            }

            public function whenDelivered(User $recipient): array
            {
                return [];
            }
        };
    }

    public function test_policy_refusal_means_no_push_even_if_caller_listed_the_user(): void
    {
        [$guest, $owner] = [$this->userWithDevice(), $this->userWithDevice()];

        $queued = app(SendsPush::class)->toUsers([$guest, $owner], $this->message(), $this->policy($guest));

        $this->assertSame(1, $queued);
        $this->assertSame([$guest->id], array_column($this->sent, 'user'));
    }

    public function test_a_disabled_account_gets_no_push_even_if_the_policy_allows_it(): void
    {
        [$enabled, $disabled] = [$this->userWithDevice(), $this->userWithDevice()];
        $disabled->forceFill(['disabled_at' => now()])->save();

        $queued = app(SendsPush::class)->toUsers([$enabled, $disabled], $this->message(), $this->policy($enabled, $disabled));

        $this->assertSame(1, $queued);
        $this->assertSame([$enabled->id], array_column($this->sent, 'user'));
    }

    public function test_a_push_queued_before_the_account_was_disabled_is_not_delivered(): void
    {
        $user = $this->userWithDevice();
        $subscription = PushSubscription::query()->where('user_id', $user->id)->sole();
        $user->forceFill(['disabled_at' => now()])->save();

        (new DeliverPush($subscription->id, '{"title":"t"}'))->handle(app(WebPushTransport::class));

        $this->assertSame([], $this->sent);
    }

    public function test_preferences_are_honoured(): void
    {
        $user = $this->userWithDevice();
        NotificationPreference::forUser($user)->update(['messages_push' => false]);

        $this->assertSame(0, app(SendsPush::class)->toUsers([$user], $this->message(), $this->policy($user)));
        $this->assertSame([], $this->sent);
    }

    public function test_nothing_is_sent_without_vapid_config(): void
    {
        config(['webpush.vapid.private_key' => null]);
        $user = $this->userWithDevice();

        $this->assertSame(0, app(SendsPush::class)->toUsers([$user], $this->message(), $this->policy($user)));
    }

    public function test_expired_subscriptions_are_deleted(): void
    {
        $user = $this->userWithDevice('https://push.example.test/gone');
        $user->refresh();
        PushSubscription::query()->where('user_id', $user->id)->update(['endpoint' => 'https://push.example.test/gone']);

        app(SendsPush::class)->toUsers([$user], $this->message(), $this->policy($user));

        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_payload_is_bounded_and_same_origin_only(): void
    {
        $payload = (new PushMessage(NotificationType::Messages, str_repeat('t', 500), str_repeat('b', 500), '//evil.example.test/x'))->toPayload();

        $this->assertSame(120, mb_strlen($payload['title']));
        $this->assertSame(240, mb_strlen($payload['body']));
        $this->assertSame('/', $payload['url']);
        $this->assertSame('/lists/1', $this->message()->toPayload()['url']);
    }
}
