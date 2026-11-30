<?php

use App\Http\Controllers\Auth\OAuthLoginController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Middleware\RequireConfiguredSignIn;
use Illuminate\Support\Facades\Route;

// Home page
Route::get('/', function () {
    return view('welcome');
});

// Sign-in through the identity provider. The routes answer 404 until the application has a
// client there (OAUTH_* in .env); docs/IDENTITY.md.
Route::middleware(RequireConfiguredSignIn::class)->group(function (): void {
    Route::get('/login', fn () => view('auth.login'))->middleware('guest')->name('login');
    Route::get('/oauth/redirect', [OAuthLoginController::class, 'redirect'])
        ->middleware('throttle:sign-in')
        ->name('oauth.redirect');
    Route::get('/oauth/callback', [OAuthLoginController::class, 'callback'])
        ->middleware('throttle:sign-in')
        ->name('oauth.callback');
});

// Outside `auth` and the configuration check: a page left open past its session, or a
// deploy whose client was removed, must still be able to sign out. The package signs out
// locally when no provider is configured, and at the provider otherwise.
Route::post('/logout', [OAuthLoginController::class, 'logout'])
    ->middleware('throttle:sign-out')
    ->name('logout');

// Web Push + notification preferences (stream: PWA). Session auth + CSRF. Each route is named
// after its API operation (`push.subscriptions.create`, ...) so the API stream can move the
// group under the operation registry by swapping the registration, not the controllers.
Route::middleware('auth')->group(function (): void {
    Route::view('/settings/notifications', 'settings.notifications')->name('settings.notifications');
    Route::post('/push/subscriptions', [PushSubscriptionController::class, 'store'])
        ->middleware('throttle:push-subscriptions')
        ->name('push.subscriptions.create');
    Route::delete('/push/subscriptions', [PushSubscriptionController::class, 'destroy'])
        ->middleware('throttle:push-subscriptions')
        ->name('push.subscriptions.delete');
    Route::get('/notifications/preferences', [NotificationPreferenceController::class, 'show'])
        ->name('notifications.preferences.get');
    Route::put('/notifications/preferences', [NotificationPreferenceController::class, 'update'])
        ->middleware('throttle:notification-preferences')
        ->name('notifications.preferences.update');
});
