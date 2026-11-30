<?php

namespace Tests\Feature\Push;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class PushSubscriptionEndpointsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function body(string $endpoint = 'https://push.example.test/send/abc'): array
    {
        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BPubKey_-abc123', 'auth' => 'authSecret_-1']];
    }

    public function test_guests_are_turned_away(): void
    {
        $this->postJson('/push/subscriptions', $this->body())->assertUnauthorized();
        $this->deleteJson('/push/subscriptions', ['endpoint' => 'https://push.example.test/x'])->assertUnauthorized();
        $this->getJson('/notifications/preferences')->assertUnauthorized();
    }

    public function test_subscribe_stores_and_is_idempotent(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/push/subscriptions', $this->body())->assertCreated();
        $this->actingAs($user)->postJson('/push/subscriptions', $this->body())->assertOk();

        $this->assertSame(1, PushSubscription::query()->where('user_id', $user->id)->count());
    }

    public function test_a_device_moves_to_the_account_that_signs_in_on_it(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $this->actingAs($a)->postJson('/push/subscriptions', $this->body())->assertCreated();
        $this->actingAs($b)->postJson('/push/subscriptions', $this->body())->assertOk();

        $this->assertSame(0, PushSubscription::query()->where('user_id', $a->id)->count());
        $this->assertSame(1, PushSubscription::query()->where('user_id', $b->id)->count());
    }

    public function test_validation_rejects_bad_input(): void
    {
        $user = User::factory()->create();

        foreach ([
            ['endpoint' => 'http://push.example.test/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']],
            ['endpoint' => 'https://push.example.test/'.str_repeat('a', 2100), 'keys' => ['p256dh' => 'a', 'auth' => 'b']],
            ['endpoint' => 'https://push.example.test/x'],
            ['endpoint' => 'https://push.example.test/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b', 'extra' => 'c']],
            ['endpoint' => 'https://push.example.test/x', 'keys' => ['p256dh' => 'not valid!', 'auth' => 'b']],
        ] as $payload) {
            $this->actingAs($user)->postJson('/push/subscriptions', $payload)->assertUnprocessable();
        }
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_device_cap_per_user(): void
    {
        config(['webpush.max_subscriptions_per_user' => 2]);
        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/push/subscriptions', $this->body('https://push.example.test/1'))->assertCreated();
        $this->actingAs($user)->postJson('/push/subscriptions', $this->body('https://push.example.test/2'))->assertCreated();
        $this->actingAs($user)->postJson('/push/subscriptions', $this->body('https://push.example.test/3'))->assertUnprocessable();
    }

    public function test_unsubscribe_only_removes_own_subscription(): void
    {
        [$a, $b] = [User::factory()->create(), User::factory()->create()];
        $this->actingAs($a)->postJson('/push/subscriptions', $this->body())->assertCreated();

        $this->actingAs($b)->deleteJson('/push/subscriptions', ['endpoint' => 'https://push.example.test/send/abc'])->assertNoContent();
        $this->assertSame(1, PushSubscription::query()->count());

        $this->actingAs($a)->deleteJson('/push/subscriptions', ['endpoint' => 'https://push.example.test/send/abc'])->assertNoContent();
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_subscribe_is_throttled_in_its_own_bucket(): void
    {
        $user = User::factory()->create();
        RateLimiter::clear('push-subscriptions');

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($user)->postJson('/push/subscriptions', $this->body('https://push.example.test/'.($i % 2)))->assertSuccessful();
        }
        $this->actingAs($user)->postJson('/push/subscriptions', $this->body())->assertStatus(429);
    }

    public function test_preferences_read_and_update(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/notifications/preferences')
            ->assertOk()
            ->assertJsonPath('preferences.messages.push', true)
            ->assertJsonPath('preferences.new_items.push', false);

        $this->actingAs($user)->putJson('/notifications/preferences', ['preferences' => [
            'new_items' => ['push' => true], 'messages' => ['email' => false],
        ]])->assertOk()
            ->assertJsonPath('preferences.new_items.push', true)
            ->assertJsonPath('preferences.messages.email', false)
            ->assertJsonPath('preferences.messages.push', true);
    }

    public function test_preferences_reject_unknown_types_and_non_booleans(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->putJson('/notifications/preferences', ['preferences' => ['claims' => ['push' => true]]])->assertUnprocessable();
        $this->actingAs($user)->putJson('/notifications/preferences', ['preferences' => ['messages' => ['push' => 'maybe']]])->assertUnprocessable();
    }
}
