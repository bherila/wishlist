<?php

namespace Tests\Support\OwnerSurfaces\Registrations;

use App\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\OwnerSurfaces\CensusFixture as F;
use Tests\Support\OwnerSurfaces\OwnerSurface;
use Tests\Support\OwnerSurfaces\SurfaceRegistrations;
use Tests\TestCase;

/** Exercise each administrative operation against the same claimed-item/privacy fixture. */
final class AdminSurfaces implements SurfaceRegistrations
{
    public function surfaces(): array
    {
        $requests = [
            'admin.users.search' => ['GET', fn (F $f): string => '/admin/users?q=Olive', fn (F $f): array => []],
            'admin.lists.list' => ['GET', fn (F $f): string => '/admin/users/'.$f->owner->id.'/lists', fn (F $f): array => []],
            'admin.lists.get' => ['GET', fn (F $f): string => '/admin/users/'.$f->owner->id.'/lists/'.$f->list->id, fn (F $f): array => []],
            'admin.lists.create' => ['POST', fn (F $f): string => '/admin/users/'.$f->owner->id.'/lists', fn (F $f): array => ['title' => 'Another', 'occasion' => 'other']],
            'admin.lists.update' => ['PUT', fn (F $f): string => '/admin/users/'.$f->owner->id.'/lists/'.$f->list->id, fn (F $f): array => ['title' => 'Updated']],
            'admin.items.create' => ['POST', fn (F $f): string => '/admin/users/'.$f->owner->id.'/lists/'.$f->list->id.'/items', fn (F $f): array => ['name' => 'New thing']],
            'admin.items.update' => ['PUT', fn (F $f): string => '/admin/users/'.$f->owner->id.'/items/'.$f->claimedItem->id, fn (F $f): array => ['name' => 'Renamed teapot']],
            'admin.items.delete' => ['DELETE', fn (F $f): string => '/admin/users/'.$f->owner->id.'/items/'.$f->claimedItem->id, fn (F $f): array => []],
            'admin.items.reorder' => ['POST', fn (F $f): string => '/admin/users/'.$f->owner->id.'/lists/'.$f->list->id.'/items/reorder', fn (F $f): array => ['item_ids' => array_reverse($f->list->items()->orderBy('position')->pluck('id')->all())]],
            'admin.members.list' => ['GET', fn (F $f): string => '/admin/users/'.$f->owner->id.'/lists/'.$f->list->id.'/members', fn (F $f): array => []],
            'admin.members.update' => ['PUT', fn (F $f): string => '/admin/users/'.$f->owner->id.'/lists/'.$f->list->id.'/members/'.$f->guestMember->id, fn (F $f): array => ['role' => 'owner']],
            'admin.members.invite' => ['POST', fn (F $f): string => '/admin/users/'.$f->owner->id.'/lists/'.$f->list->id.'/members', fn (F $f): array => ['emails' => ['new@example.test']]],
            'admin.settings.get' => ['GET', fn (F $f): string => '/admin/settings', fn (F $f): array => []],
        ];
        $canaries = [
            'admin.users.search' => ['Olive Owner'], 'admin.lists.list' => ['Census list'],
            'admin.lists.get' => [F::CANARY_ITEM], 'admin.lists.create' => ['Another'],
            'admin.lists.update' => ['Updated'], 'admin.items.create' => ['New thing'],
            'admin.items.update' => ['Renamed teapot'], 'admin.members.invite' => ['new@example.test'],
            'admin.members.list' => ['Gwen Guest', 'pending@example.test'], 'admin.members.update' => ['Gwen Guest'],
            'admin.settings.get' => ['Duplicate check'],
        ];
        $surfaces = [];
        foreach ($requests as $id => [$method, $path, $body]) {
            $surfaces['operation:'.$id] = OwnerSurface::probe(static function (F $f, TestCase $test) use ($method, $path, $body) {
                config([
                    'agent_api.provider_administration_enabled' => true,
                    'bherila-auth.oauth_client.provider' => 'example-id',
                    'bherila-auth.oauth_client.base_url' => 'https://identity.example.test',
                    'bherila-auth.oauth_client.client_id' => 'example-client',
                    'bherila-auth.oauth_client.client_secret' => 'synthetic-secret',
                ]);
                $admin = User::factory()->create();
                $admin->forceFill(['oauth_provider' => 'example-id', 'oauth_subject' => 'census-admin'])->save();
                Http::fake(['https://identity.example.test/api/reconciliation/identity-status' => fn (ClientRequest $request) => Http::response([
                    'contract_version' => 1, 'active' => true, 'subject' => $request['subject'],
                    'credential_version' => 0, 'recovery_epoch' => 1, 'provider_administrator' => $request['subject'] === 'census-admin',
                ])]);

                $response = $test->actingAs($admin)->withCredentials()
                    ->withUnencryptedCookie((string) config('session.cookie'), 'census')
                    ->json($method, '/api/v1'.$path($f), $body($f));
                $test->assertTrue($response->isSuccessful(), $method.' '.$path($f).' '.$response->getContent());

                return $response;
            }, $canaries[$id] ?? []);
        }

        return $surfaces;
    }
}
