<?php

return [
    /*
    | Test-only sign-in for the Playwright suite (routes/e2e.php). Read through
    | App\Support\E2eLogin, which also requires APP_ENV=testing. Never set this in a deploy.
    */
    'login_enabled' => env('E2E_LOGIN_ENABLED', false),
];
