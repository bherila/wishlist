<?php

namespace Tests\Support\OwnerSurfaces\Registrations;

use App\Api\V1\Operations;
use App\Models\User;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\OwnerSurfaces\CensusFixture as F;
use Tests\Support\OwnerSurfaces\OwnerSurface;
use Tests\Support\OwnerSurfaces\SurfaceRegistrations;
use Tests\TestCase;

/**
 * The API/MCP operation registry, each operation called over /api/v1 as an owner of the
 * census list with the website's session. MCP tools run these same routes in process.
 */
final class ApiSurfaces implements SurfaceRegistrations
{
    /**
     * How to call each operation against the census fixture: method, path under /api/v1, body.
     *
     * @return array<string, array{0: string, 1: \Closure(F): string, 2?: \Closure(F): array<string, mixed>}>
     */
    public static function requests(): array
    {
        return [
            'context.get' => ['GET', fn (F $f) => '/context'],
            'lists.list' => ['GET', fn (F $f) => '/lists'],
            'lists.get' => ['GET', fn (F $f) => '/lists/'.$f->list->id],
            'lists.create' => ['POST', fn (F $f) => '/lists', fn (F $f) => ['title' => 'Another', 'occasion' => 'birthday']],
            'lists.update' => ['PUT', fn (F $f) => '/lists/'.$f->list->id, fn (F $f) => ['title' => 'Renamed']],
            'lists.archive' => ['POST', fn (F $f) => '/lists/'.$f->list->id.'/archive'],
            'items.create' => ['POST', fn (F $f) => '/lists/'.$f->list->id.'/items', fn (F $f) => ['name' => 'New thing', 'specs' => [['name' => 'Size', 'value' => 'M', 'flexible' => true]], 'options' => [['name' => 'Other thing', 'url' => 'https://example.com/other', 'price_estimate_cents' => 1999]], 'priority' => 'high', 'substitutes' => 'similar_ok']],
            'items.update' => ['PUT', fn (F $f) => '/items/'.$f->claimedItem->id, fn (F $f) => ['name' => 'Renamed teapot', 'quantity' => 2]],
            'items.delete' => ['DELETE', fn (F $f) => '/items/'.$f->claimedItem->id],
            'items.move_to_already_have' => ['POST', fn (F $f) => '/items/'.$f->claimedItem->id.'/move-to-already-have'],
            'items.reorder' => ['POST', fn (F $f) => '/lists/'.$f->list->id.'/items/reorder', fn (F $f) => ['item_ids' => array_reverse($f->list->items()->orderBy('position')->pluck('id')->all())]],
            'items.follow' => ['POST', fn (F $f) => '/items/'.$f->claimedItem->id.'/follow'],
            'items.unfollow' => ['DELETE', fn (F $f) => '/items/'.$f->claimedItem->id.'/follow'],
            'items.suggest_details' => ['GET', fn (F $f) => '/item-detail-suggestions'],
            'already_have.create' => ['POST', fn (F $f) => '/lists/'.$f->list->id.'/already-have', fn (F $f) => ['name' => 'Waffle iron', 'url' => 'https://example.test/waffle']],
            'already_have.update' => ['PUT', fn (F $f) => '/already-have/'.$f->alreadyHave->id, fn (F $f) => ['notes' => 'Red one']],
            'already_have.delete' => ['DELETE', fn (F $f) => '/already-have/'.$f->alreadyHave->id],
            'claims.claim' => ['POST', fn (F $f) => '/items/'.$f->plainItem->id.'/claim', fn (F $f) => ['quantity' => 1]],
            'claims.claim_on_behalf' => ['POST', fn (F $f) => '/items/'.$f->plainItem->id.'/claim-on-behalf', fn (F $f) => ['on_behalf_of' => $f->list->activeMembers()->where('user_id', $f->otherGuest->id)->sole()->id]],
            'claims.withdraw' => ['POST', fn (F $f) => '/items/'.$f->plainItem->id.'/withdraw-recording', fn (F $f) => ['recording' => '999999']],
            'claims.update' => ['PUT', fn (F $f) => '/items/'.$f->claimedItem->id.'/claim', fn (F $f) => ['done' => true]],
            'gifts.create' => ['POST', fn (F $f) => '/lists/'.$f->list->id.'/gifts', fn (F $f) => ['name' => 'Rain boots']],
            'gifts.update' => ['PUT', fn (F $f) => '/gifts/'.$f->gift->id, fn (F $f) => ['notes' => 'Navy']],
            'gifts.delete' => ['DELETE', fn (F $f) => '/gifts/'.$f->gift->id],
            'gifts.matches.create' => ['POST', fn (F $f) => '/gifts/'.$f->gift->id.'/matches', fn (F $f) => ['item' => $f->partialItem->id]],
            'gifts.matches.dismiss' => ['POST', fn (F $f) => '/gift-matches/'.$f->match->id.'/dismiss'],
            'gifts.link' => ['POST', fn (F $f) => '/gifts/'.$f->gift->id.'/link', fn (F $f) => ['item' => $f->plainItem->id]],
            'claims.release' => ['DELETE', fn (F $f) => '/items/'.$f->claimedItem->id.'/claim'],
            'messages.list' => ['GET', fn (F $f) => '/items/'.$f->claimedItem->id.'/messages'],
            'messages.post' => ['POST', fn (F $f) => '/items/'.$f->claimedItem->id.'/messages', fn (F $f) => ['body' => 'Owner reply', 'audience' => 'guests']],
            'members.list' => ['GET', fn (F $f) => '/lists/'.$f->list->id.'/members'],
            'members.invite' => ['POST', fn (F $f) => '/lists/'.$f->list->id.'/members', fn (F $f) => ['emails' => ['new@example.test']]],
            'members.resend' => ['POST', fn (F $f) => '/lists/'.$f->list->id.'/members/'.$f->pendingMember->id.'/resend'],
            'members.update' => ['PUT', fn (F $f) => '/lists/'.$f->list->id.'/members/'.$f->guestMember->id, fn (F $f) => ['role' => 'owner']],
            'members.remove' => ['DELETE', fn (F $f) => '/lists/'.$f->list->id.'/members/'.$f->guestMember->id],
            'invites.suggest' => ['GET', fn (F $f) => '/lists/'.$f->list->id.'/invites/suggest?q='],
            'ai_key.get' => ['GET', fn (F $f) => '/me/ai-key'],
            'ai_key.update' => ['PUT', fn (F $f) => '/me/ai-key', fn (F $f) => ['provider' => 'anthropic', 'api_key' => 'sk-test-census-0000']],
            'ai_key.delete' => ['DELETE', fn (F $f) => '/me/ai-key'],
            'notifications.preferences.get' => ['GET', fn (F $f) => '/notification-preferences'],
            'notifications.preferences.update' => ['PUT', fn (F $f) => '/notification-preferences', fn (F $f) => ['preferences' => ['messages' => ['email' => false]]]],
            'push.subscriptions.create' => ['POST', fn (F $f) => '/push-subscriptions', fn (F $f) => ['endpoint' => 'https://push.example.test/1', 'keys' => ['p256dh' => 'BPk', 'auth' => 'au']]],
            'push.subscriptions.delete' => ['DELETE', fn (F $f) => '/push-subscriptions', fn (F $f) => ['endpoint' => 'https://push.example.test/1']],
        ];
    }

    /** @return TestResponse<Response> */
    public static function call(TestCase $t, User $as, string $operation, F $f): TestResponse
    {
        $request = self::requests()[$operation];
        $body = isset($request[2]) ? ($request[2])($f) : [];

        return $t->actingAs($as)
            ->withCredentials()
            ->withUnencryptedCookie((string) config('session.cookie'), 'census')
            ->json($request[0], '/api/v1'.($request[1])($f), $body);
    }

    /** @param list<string> $canaries */
    private static function probe(string $id, array $canaries = []): OwnerSurface
    {
        return OwnerSurface::probe(fn (F $f, TestCase $t) => self::call($t, $f->owner, $id, $f), $canaries);
    }

    public function surfaces(): array
    {
        $probe = self::probe(...);
        $refused = fn (string $id, string $reason): OwnerSurface => OwnerSurface::refused(function (F $f, TestCase $t) use ($id): never {
            $response = self::call($t, $f->owner, $id, $f);
            $t->assertSame(403, $response->getStatusCode(), (string) $response->getContent());

            // The refusal's own words; with APP_DEBUG the body also carries a stack trace.
            throw new HttpException(403, (string) $response->json('message'));
        }, $reason);

        $surfaces = [
            'operation:context.get' => OwnerSurface::exempt('Describes the credential (who, scopes, operation ids); reads no list.'),
            'operation:lists.list' => $probe('lists.list', ['Census list']),
            'operation:lists.get' => $probe('lists.get', [F::CANARY_ITEM, 'Place setting']),
            'operation:lists.create' => $probe('lists.create', ['Another']),
            'operation:lists.update' => $probe('lists.update', [F::CANARY_ITEM]),
            'operation:lists.archive' => $probe('lists.archive', [F::CANARY_ITEM]),
            'operation:items.create' => $probe('items.create', ['New thing']),
            'operation:items.update' => $probe('items.update', ['Renamed teapot']),
            'operation:items.delete' => $probe('items.delete'),
            'operation:items.move_to_already_have' => $probe('items.move_to_already_have'),
            'operation:items.reorder' => $probe('items.reorder'),
            'operation:items.follow' => $probe('items.follow'),
            'operation:items.unfollow' => $probe('items.unfollow'),
            'operation:items.suggest_details' => $probe('items.suggest_details'),
            'operation:already_have.create' => $probe('already_have.create', ['Waffle iron']),
            'operation:already_have.update' => $probe('already_have.update', ['Census stand mixer']),
            'operation:already_have.delete' => $probe('already_have.delete'),
            'operation:claims.claim' => $refused('claims.claim', 'Claims are for guests; an owner gets a 403.'),
            'operation:claims.claim_on_behalf' => $refused('claims.claim_on_behalf', 'Only guests can record claims.'),
            'operation:claims.withdraw' => $refused('claims.withdraw', 'Only guests can withdraw recordings.'),
            'operation:claims.update' => $refused('claims.update', 'Claims are for guests; an owner gets a 403.'),
            'operation:gifts.create' => $refused('gifts.create', 'Other gifts are for guests; an owner gets a 403.'),
            'operation:gifts.update' => $refused('gifts.update', 'Other gifts are for guests; an owner gets a 403.'),
            'operation:gifts.delete' => $refused('gifts.delete', 'Other gifts are for guests; an owner gets a 403.'),
            'operation:gifts.matches.create' => $refused('gifts.matches.create', 'Other gifts are for guests; an owner gets a 403.'),
            'operation:gifts.matches.dismiss' => $refused('gifts.matches.dismiss', 'Other gifts are for guests; an owner gets a 403.'),
            'operation:gifts.link' => $refused('gifts.link', 'Other gifts are for guests; an owner gets a 403.'),
            'operation:claims.release' => $refused('claims.release', 'Claims are for guests; an owner gets a 403.'),
            'operation:messages.list' => $probe('messages.list', [F::CANARY_QUESTION, F::CANARY_ANSWER, F::CANARY_ITEM]),
            'operation:messages.post' => $probe('messages.post', ['everyone']),
            'operation:members.list' => $probe('members.list', ['Gwen Guest', 'pending@example.test']),
            'operation:members.invite' => $probe('members.invite', ['new@example.test']),
            'operation:members.resend' => $probe('members.resend', ['pending@example.test']),
            'operation:members.update' => $probe('members.update', ['Gwen Guest']),
            'operation:members.remove' => $probe('members.remove'),
            'operation:invites.suggest' => $probe('invites.suggest'),
            'operation:ai_key.get' => OwnerSurface::exempt('The caller\'s own model key settings; reads no list.'),
            'operation:ai_key.update' => OwnerSurface::exempt('Writes the caller\'s own model key; returns only its settings.'),
            'operation:ai_key.delete' => OwnerSurface::exempt('Removes the caller\'s own model key; reads no list.'),
            'operation:notifications.preferences.get' => $probe('notifications.preferences.get'),
            'operation:notifications.preferences.update' => OwnerSurface::exempt('Writes the caller\'s own switches; returns only them (same shape as .get, which is probed).'),
            'operation:push.subscriptions.create' => OwnerSurface::exempt('Stores the caller\'s own push endpoint; no list data.'),
            'operation:push.subscriptions.delete' => OwnerSurface::exempt('Deletes the caller\'s own push endpoint; no list data.'),

            'route:api.openapi' => OwnerSurface::exempt('The REST contract, generated from the registry; describes operations, holds no list data.'),
            'route:api.v1.client' => OwnerSurface::exempt('A TypeScript client generated from the registry; holds no list data.'),
            'route:api.v1.mcp' => OwnerSurface::exempt('MCP tools run the operations\' own /api/v1 routes in process; each operation is probed above.'),
            'route:api.v1.mcp.preflight' => OwnerSurface::exempt('CORS preflight; no body.'),
            'route:GET|OPTIONS|HEAD .well-known/oauth-authorization-server' => OwnerSurface::exempt('Agent OAuth server metadata; no user or list data.'),
            'route:GET|OPTIONS|HEAD .well-known/oauth-protected-resource/api/v1' => OwnerSurface::exempt('Protected-resource metadata for /api/v1; no user or list data.'),
            'route:GET|OPTIONS|HEAD .well-known/oauth-protected-resource/api/v1/mcp' => OwnerSurface::exempt('Protected-resource metadata for /api/v1/mcp; no user or list data.'),
            'route:POST oauth/register' => OwnerSurface::exempt('Dynamic client registration; stores a client, no list data.'),
            'route:OPTIONS oauth/register' => OwnerSurface::exempt('CORS preflight; no body.'),
            'route:OPTIONS oauth/token' => OwnerSurface::exempt('CORS preflight; no body.'),
            'route:passport.token' => OwnerSurface::exempt('Issues OAuth tokens; no list data.'),
            'route:passport.token.refresh' => OwnerSurface::exempt('Refreshes OAuth tokens; no list data.'),
            'route:passport.authorizations.authorize' => OwnerSurface::exempt('OAuth consent screen: the client and the scopes it asks for; no list data.'),
            'route:passport.authorizations.approve' => OwnerSurface::exempt('Approves an OAuth consent; redirects with a code, no list data.'),
            'route:passport.authorizations.deny' => OwnerSurface::exempt('Denies an OAuth consent; no list data.'),
        ];

        // Each operation's route is the one its operation probe calls.
        foreach (app(OperationRegistry::class)->all() as $operation) {
            $surfaces['route:'.Operations::ROUTE_PREFIX.$operation->id] = OwnerSurface::exempt("Served by operation:{$operation->id}, which calls this route.");
        }

        return $surfaces;
    }
}
