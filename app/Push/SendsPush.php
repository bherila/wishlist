<?php

namespace App\Push;

use App\Jobs\DeliverPush;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;

/**
 * The one entry point domain events call to push:
 *
 *     app(SendsPush::class)->toUsers($recipients, $message, $policy);
 *
 * Per recipient it applies, in order: the account gate (User::canLogin(), the same check the
 * mail side makes: a disabled account gets nothing), the caller's PushRecipientPolicy
 * (audience), the user's preference for the message type, then one queued delivery per
 * subscription; DeliverPush checks the account again when it runs.
 * Nothing is sent when VAPID is unconfigured.
 */
final class SendsPush
{
    /**
     * @param  iterable<User>  $recipients
     * @return int deliveries queued
     */
    public function toUsers(iterable $recipients, PushMessage $message, PushRecipientPolicy $policy): int
    {
        if (! self::configured()) {
            return 0;
        }

        $queued = 0;
        $payload = json_encode($message->toPayload(), JSON_THROW_ON_ERROR);

        foreach ($recipients as $user) {
            if (! $user->canLogin()) {
                continue;
            }
            if (! $policy->mayReceive($user, $message)) {
                continue;
            }
            if (! NotificationPreference::forUser($user)->wants($message->type, 'push')) {
                continue;
            }
            foreach (PushSubscription::query()->where('user_id', $user->id)->pluck('id') as $id) {
                dispatch((new DeliverPush((int) $id, $payload))->through($policy->whenDelivered($user)));
                $queued++;
            }
        }

        return $queued;
    }

    public static function configured(): bool
    {
        return filled(config('webpush.vapid.public_key'))
            && filled(config('webpush.vapid.private_key'))
            && filled(config('webpush.vapid.subject'));
    }
}
