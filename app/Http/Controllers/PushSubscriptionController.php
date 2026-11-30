<?php

namespace App\Http\Controllers;

use App\Http\Requests\Push\DeletePushSubscriptionRequest;
use App\Http\Requests\Push\StorePushSubscriptionRequest;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * Operations `push.subscriptions.create` / `push.subscriptions.delete`. Session auth + CSRF
 * for now; the API stream moves these under its operation registry (routes/web.php).
 */
class PushSubscriptionController extends Controller
{
    public function store(StorePushSubscriptionRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $endpoint = (string) $request->validated('endpoint');
        $hash = PushSubscription::hashEndpoint($endpoint);

        $existing = PushSubscription::query()->where('endpoint_hash', $hash)->first();
        $max = (int) config('webpush.max_subscriptions_per_user');
        if ($existing === null && PushSubscription::query()->where('user_id', $user->id)->count() >= $max) {
            return response()->json(['message' => 'Too many devices subscribed.'], 422);
        }

        // The endpoint is the device: if another account used this browser last, it moves here.
        $subscription = PushSubscription::query()->updateOrCreate(['endpoint_hash' => $hash], [
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'p256dh_key' => (string) $request->validated('keys.p256dh'),
            'auth_token' => (string) $request->validated('keys.auth'),
            'content_encoding' => (string) ($request->validated('content_encoding') ?? 'aes128gcm'),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
        ]);

        return response()->json(['id' => $subscription->id], $subscription->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(DeletePushSubscriptionRequest $request): JsonResponse
    {
        PushSubscription::query()
            ->where('user_id', $request->user()?->id)
            ->where('endpoint_hash', PushSubscription::hashEndpoint((string) $request->validated('endpoint')))
            ->delete();

        return response()->json(null, 204);
    }
}
