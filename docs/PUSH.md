# PWA and Web Push

Wishlist is an installable PWA (`public/manifest.webmanifest`, `public/sw.js`, icons in
`public/icons/`, regenerated from the SVGs with `scripts/pwa/generate-icons.sh`) and sends
Web Push with VAPID. No vendor accounts are involved.

## Setup

`php artisan webpush:vapid` prints a key pair. Set `VAPID_SUBJECT` (a `mailto:` or `https:`
contact), `VAPID_PUBLIC_KEY` and `VAPID_PRIVATE_KEY`. Rotating the pair invalidates every
subscription. With any of the three unset, `SendsPush` sends nothing.

## Sending (domain events)

```php
app(\App\Push\SendsPush::class)->toUsers($recipients, new PushMessage(NotificationType::Messages, $title, $body, '/lists/...', tag: 'item-...'), $policy);
```

**The audience rule is enforced by the caller.** A push is shown on a lock screen and held by
a third-party push service, so it must contain only what every recipient may see. The caller
builds `$recipients` from `ListViewer` (owners never receive anything about claims or
`guests`-audience messages) and passes a `PushRecipientPolicy` that `SendsPush` asks again per
recipient, so a mistake in the list fails closed. `SendsPush` then skips a disabled account
(`User::canLogin()`, the check the mail side makes; `DeliverPush` repeats it), applies the user's
`notification_preferences` and queues one `DeliverPush` job per device; a 404/410 from the push
service deletes the subscription. The policy also says what is asked again when the queue delivers
the push (`whenDelivered()`; `StillMayRead` for a list), so nothing reaches someone removed since.
`tests/Feature/Push/SendsPushTest.php` pins this with a fake policy.

## Client

`resources/js/push/` (subscribe, permission, SW registration), `resources/js/pwa/` (platform
detection, `useInstallState()`, `<InstallPrompt />`). iOS only supports Web Push from an app
added to the Home Screen (16.4+), so the settings page offers "Turn on notifications" only
once installed there. Routes are named after their API operations (`push.subscriptions.create`,
`push.subscriptions.delete`, `notifications.preferences.get|update`) so the API registry can adopt them.

The service worker caches only `/offline.html` and never an API or page response.
