<?php

namespace Tests\Support\OwnerSurfaces\Registrations;

use Illuminate\Support\Facades\Route;
use Tests\Support\OwnerSurfaces\CensusFixture as F;
use Tests\Support\OwnerSurfaces\OwnerSurface;
use Tests\Support\OwnerSurfaces\SurfaceRegistrations;
use Tests\TestCase;

/** Sign-in, framework, push settings and web UI shell routes. The shells load data from the API, whose operations register separately. */
final class TemplateRouteSurfaces implements SurfaceRegistrations
{
    public function surfaces(): array
    {
        return [
            // Registered only with APP_ENV=testing and E2E_LOGIN_ENABLED=true (routes/e2e.php), so
            // it is classified when present and absent from the census otherwise.
            ...(Route::has('e2e.login') ? ['route:e2e.login' => OwnerSurface::exempt('Test-only sign-in for the Playwright suite; never registered outside APP_ENV=testing with E2E_LOGIN_ENABLED=true; renders no list data.')] : []),
            'route:home' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->actingAs($f->owner)->get('/')),
            'route:lists.show' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->actingAs($f->owner)->get('/lists/'.$f->list->id)),
            'route:lists.items.show' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->actingAs($f->owner)->get('/lists/'.$f->list->id.'/items/'.$f->claimedItem->id)),
            'route:GET|HEAD up' => OwnerSurface::exempt('Framework health check; no user or list data.'),
            'route:login' => OwnerSurface::exempt('Sign-in page for guests (redirects a signed-in user); no list data.'),
            'route:logout' => OwnerSurface::exempt('Ends the session; no list data.'),
            'route:oauth.redirect' => OwnerSurface::exempt('Redirect to the identity provider; no list data.'),
            'route:oauth.callback' => OwnerSurface::exempt('Provider callback; applies invitations but renders no list data.'),
            'route:storage.local' => OwnerSurface::exempt('Signed local-disk file URLs; the app stores no list files.'),
            'route:storage.local.upload' => OwnerSurface::exempt('Signed local-disk upload URLs; the app stores no list files.'),
            'route:notifications.preferences.get' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->actingAs($f->owner)->getJson('/notifications/preferences')),
            'route:notifications.preferences.update' => OwnerSurface::exempt('Writes the caller\'s own switches; returns only them (same shape as .get, which is probed).'),
            'route:settings.notifications' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->actingAs($f->owner)->get('/settings/notifications')),
            'route:admin.settings' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->actingAs($f->owner)->get('/admin/settings')),
            'route:push.subscriptions.create' => OwnerSurface::exempt('Stores the caller\'s own push endpoint; no list data.'),
            'route:push.subscriptions.delete' => OwnerSurface::exempt('Deletes the caller\'s own push endpoint; no list data.'),
        ];
    }
}
