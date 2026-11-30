<?php

/*
| Web Push (VAPID). Generate a key pair with `php artisan webpush:vapid`, put the three
| values in the environment, and keep the private key secret. The public key is served
| to the browser in a <meta name="vapid-public-key"> tag. docs/PUSH.md.
*/

return [
    'vapid' => [
        'subject' => env('VAPID_SUBJECT'),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

    // Seconds a push service may hold a message for an offline device.
    'ttl' => 60 * 60 * 24,

    // Subscriptions one account may hold (one per browser or installed app).
    'max_subscriptions_per_user' => 10,
];
