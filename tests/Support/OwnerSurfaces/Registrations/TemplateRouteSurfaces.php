<?php

namespace Tests\Support\OwnerSurfaces\Registrations;

use Tests\Support\OwnerSurfaces\CensusFixture as F;
use Tests\Support\OwnerSurfaces\OwnerSurface;
use Tests\Support\OwnerSurfaces\SurfaceRegistrations;
use Tests\TestCase;

/** Routes that exist before any list route: sign-in, framework, push settings. */
final class TemplateRouteSurfaces implements SurfaceRegistrations
{
    public function surfaces(): array
    {
        return [
            'route:GET|HEAD /' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->actingAs($f->owner)->get('/')),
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
            'route:push.subscriptions.create' => OwnerSurface::exempt('Stores the caller\'s own push endpoint; no list data.'),
            'route:push.subscriptions.delete' => OwnerSurface::exempt('Deletes the caller\'s own push endpoint; no list data.'),
        ];
    }
}
