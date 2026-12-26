<?php

use App\Http\Controllers\Auth\OAuthLoginController;
use App\Http\Controllers\HeldReplyController;
use App\Http\Controllers\JoinController;
use App\Http\Controllers\ListLinkController;
use App\Http\Controllers\MailUnsubscribeController;
use App\Http\Controllers\MemberInvitationController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Middleware\RequireConfiguredSignIn;
use App\Models\User;
use App\Support\E2eLogin;
use App\Support\ProviderAdministration;
use BWH\Auth\OAuth\Server\AgentOAuthServer;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Home page: the dashboard when signed in, the landing page otherwise.
Route::get('/', fn () => auth()->check() ? view('lists.dashboard') : view('welcome'))->name('home');

// Page shells for the web UI. They carry no list data: each screen loads it from /api/v1,
// where ListViewer decides what the viewer may see (and answers 404 for no access).
Route::middleware('auth')->group(function (): void {
    Route::get('/lists/{list}', fn (string $list) => view('lists.show', ['listId' => $list]))
        ->where('list', '[0-9A-Za-z]{26}')
        ->name('lists.show');
    Route::get('/lists/{list}/items/{item}', fn (string $list, string $item) => view('lists.item', ['listId' => $list, 'itemId' => $item]))
        ->where(['list' => '[0-9A-Za-z]{26}', 'item' => '[0-9A-Za-z]{26}'])
        ->name('lists.items.show');
});

// Sign-in through the identity provider. The routes answer 404 until the application has a
// client there (OAUTH_* in .env); docs/IDENTITY.md.
Route::middleware(RequireConfiguredSignIn::class)->group(function (): void {
    Route::get('/login', [OAuthLoginController::class, 'login'])->middleware('guest')->name('login');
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
    // Provider administrators only; anyone else gets a 404, as for the admin API.
    Route::get('/admin/settings', static function (Request $request): View {
        $user = $request->user();
        abort_unless($user instanceof User && app(ProviderAdministration::class)->allows($user), 404);

        return view('admin.settings');
    })->name('admin.settings');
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

// The agent OAuth server's discovery documents and dynamic client registration
// (auth-laravel's agent preset), outside the web group: machine endpoints.
AgentOAuthServer::routes(registrationThrottle: 'throttle:oauth-register');

// Passport's token endpoint ships with the default `throttle`, which has no bucket of its
// own (RouteThrottleCensusTest). Give it one.
foreach (Route::getRoutes()->getRoutes() as $route) {
    if ($route->getName() === 'passport.token') {
        $route->action['middleware'] = [
            ...array_values(array_diff((array) ($route->action['middleware'] ?? []), ['throttle'])),
            'throttle:oauth-token',
        ];
    }
}

// Reply-by-email (docs/MAIL.md). A reply sent with someone's reply address from another address
// is held; the bound recipient gets a signed, expiring link here. GET shows it, POST posts it.
// No session needed: the link went to the bound address only. Signatures are relative (path and
// query), so a proxy that rewrites the scheme or host cannot invalidate an emailed link.
Route::middleware(['signed:relative', 'throttle:held-replies'])->group(function (): void {
    Route::get('/mail/held-replies/{inboundEmail}', [HeldReplyController::class, 'show'])
        ->whereNumber('inboundEmail')
        ->name('mail.held-replies.show');
    Route::post('/mail/held-replies/{inboundEmail}', [HeldReplyController::class, 'confirm'])
        ->whereNumber('inboundEmail')
        ->name('mail.held-replies.confirm');
});

// One-click "stop emails for this item" (RFC 8058 List-Unsubscribe in thread mail). Signed per
// recipient and item, no session; the POST is CSRF-exempt because mail clients send it bare.
Route::middleware(['signed:relative', 'throttle:mail-unsubscribe'])->group(function (): void {
    Route::get('/mail/unsubscribe/{item}/{user}', [MailUnsubscribeController::class, 'show'])
        ->where(['item' => '[0-9A-Za-z]{26}', 'user' => '[0-9]+'])
        ->name('mail.unsubscribe.show');
    Route::post('/mail/unsubscribe/{item}/{user}', [MailUnsubscribeController::class, 'store'])
        ->where(['item' => '[0-9A-Za-z]{26}', 'user' => '[0-9]+'])
        ->withoutMiddleware(ValidateCsrfToken::class)
        ->name('mail.unsubscribe');
});

// A pending member's provider invitation: its state for owners, and its acceptance link for the
// person who asked for it. Session only; never an API operation (docs/IDENTITY.md).
Route::middleware(['auth', 'throttle:invitation-links'])->group(function (): void {
    Route::get('/lists/{list}/members/{member}/invitation', [MemberInvitationController::class, 'show'])
        ->where(['list' => '[0-9A-Za-z]{26}', 'member' => '[0-9]+'])
        ->name('members.invitation.show');
});

// Links an owner shares themselves (App\Domain\Lists\Invitations\ListLinks). Session only too.
Route::middleware('auth')->group(function (): void {
    Route::get('/lists/{list}/links', [ListLinkController::class, 'index'])
        ->where('list', '[0-9A-Za-z]{26}')->middleware('throttle:invitation-links')->name('lists.links.index');
    Route::post('/lists/{list}/links', [ListLinkController::class, 'store'])
        ->where('list', '[0-9A-Za-z]{26}')->middleware('throttle:list-links')->name('lists.links.store');
    Route::delete('/lists/{list}/links/{link}', [ListLinkController::class, 'destroy'])
        ->where(['list' => '[0-9A-Za-z]{26}', 'link' => '[0-9]+'])->middleware('throttle:list-links')->name('lists.links.destroy');
    Route::post('/join/{code}', [JoinController::class, 'store'])
        ->where('code', JoinController::CODE)->middleware('throttle:join')->name('join.store');
});

// Where a list link opens. Opening it changes nothing, so a message app's preview cannot use it up.
Route::get('/join/{code}', [JoinController::class, 'show'])
    ->where('code', JoinController::CODE)->middleware([RequireConfiguredSignIn::class, 'throttle:join'])->name('join');

// The Playwright suite's sign-in: absent (404) unless APP_ENV=testing and E2E_LOGIN_ENABLED=true.
if (E2eLogin::enabled()) {
    require __DIR__.'/e2e.php';
}
