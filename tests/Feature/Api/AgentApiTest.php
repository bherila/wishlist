<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Api\V1\Mcp\CodeMode;
use App\Api\V1\Operations;
use App\Api\V1\Scopes;
use App\Models\User;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\Support\OwnerSurfaces\Registrations\ApiSurfaces;
use Tests\TestCase;

/**
 * The agent API surface: one operation registry, from which the /api/v1 routes, the
 * OpenAPI document, the MCP tools and the TypeScript client are derived.
 */
final class AgentApiTest extends TestCase
{
    use RefreshDatabase;

    /** Routes under /api/v1 that are not registry operations, each with its reason. */
    public const array NON_OPERATION_ROUTES = [
        'api.v1.client' => 'GET /api/v1/client.ts renders the caller\'s available operations; it reads no list data.',
        'api.v1.mcp' => 'The MCP endpoint; every tool on it is a registry operation run through its own route.',
        'api.v1.mcp.preflight' => 'CORS preflight for the MCP endpoint.',
    ];

    /** Guest-only operations: an owner is refused (403/422), never answered. */
    private const array OWNER_REFUSED = ['claims.claim', 'claims.claim_on_behalf', 'claims.withdraw', 'claims.update', 'claims.release', 'gifts.create', 'gifts.update', 'gifts.delete', 'gifts.matches.create', 'gifts.matches.dismiss', 'gifts.link'];

    private const string PROTOCOL_VERSION = '2025-06-18';

    #[Test]
    public function every_operation_declares_schemas_scopes_and_both_bindings(): void
    {
        $registry = app(OperationRegistry::class);
        $this->assertSame([], $registry->contractViolations());

        $ids = array_map(static fn ($operation): string => $operation->id, $registry->all());
        $this->assertSame([
            'context.get',
            'admin.users.search', 'admin.lists.list', 'admin.lists.get', 'admin.lists.create', 'admin.lists.update',
            'admin.items.create', 'admin.items.update', 'admin.items.delete', 'admin.items.reorder', 'admin.members.list', 'admin.members.invite', 'admin.members.update', 'admin.settings.get',
            'lists.list', 'lists.get', 'lists.create', 'lists.update', 'lists.archive',
            'items.create', 'items.update', 'items.delete', 'items.move_to_already_have', 'items.reorder', 'items.suggest_details',
            'already_have.create', 'already_have.update', 'already_have.delete', 'items.follow', 'items.unfollow',
            'claims.claim', 'claims.claim_on_behalf', 'claims.withdraw', 'claims.update', 'claims.release', 'gifts.create', 'gifts.update', 'gifts.delete', 'gifts.matches.create', 'gifts.matches.dismiss', 'gifts.link', 'messages.list', 'messages.post', 'members.list', 'members.invite', 'members.resend', 'members.update', 'members.remove',
            'invites.suggest', 'ai_key.get', 'ai_key.update', 'ai_key.delete', 'notifications.preferences.get', 'notifications.preferences.update',
            'push.subscriptions.create', 'push.subscriptions.delete',
        ], $ids);

        foreach ($registry->all() as $operation) {
            $this->assertIsArray($operation->input, "{$operation->id} input");
            $this->assertIsArray($operation->output, "{$operation->id} output");
            $this->assertNotNull($operation->rest, "{$operation->id} REST binding");
            $this->assertNotNull($operation->mcp, "{$operation->id} MCP binding");
            $this->assertSame(str_replace('.', '_', $operation->id), $operation->mcpName());
            $this->assertTrue($operation->requirement->scopes !== [] || $operation->requirement->authenticated, "{$operation->id} scopes");
            foreach ($operation->rest->pathParameters as $parameter) {
                $this->assertContains($parameter, (array) ($operation->input['required'] ?? []), "{$operation->id} takes {$parameter} as input");
            }
            [$class, $method] = Operations::action($operation);
            $this->assertTrue(method_exists($class, $method), "{$operation->id} handler");
        }
    }

    #[Test]
    public function rest_routes_are_derived_one_to_one_from_the_registry(): void
    {
        $registry = app(OperationRegistry::class);
        $routes = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(static fn (Route $route): bool => str_starts_with($route->uri(), 'api/v1'));

        $byName = $routes->keyBy(static fn (Route $route): string => (string) $route->getName());
        foreach ($registry->all() as $operation) {
            $route = $byName->get(Operations::ROUTE_PREFIX.$operation->id);
            $this->assertInstanceOf(Route::class, $route, "{$operation->id} has a route");
            $this->assertContains(strtoupper($operation->rest->method), $route->methods());
            $this->assertSame('api/v1'.$operation->rest->path, $route->uri());
            $this->assertContains('Bherila\McpLaravelBridge\Http\GateOperation:'.$operation->id, $route->gatherMiddleware());
        }

        $unclassified = $routes
            ->map(static fn (Route $route): string => (string) $route->getName())
            ->reject(static fn (string $name): bool => $registry->find(substr($name, strlen(Operations::ROUTE_PREFIX))) !== null
                || array_key_exists($name, self::NON_OPERATION_ROUTES))
            ->values()->all();
        $this->assertSame([], $unclassified, 'Every /api/v1 route is a registry operation or listed in NON_OPERATION_ROUTES with a reason.');
    }

    #[Test]
    public function every_path_the_web_ui_calls_is_a_registry_route(): void
    {
        $source = (string) file_get_contents(resource_path('js/api/client.ts'));
        preg_match_all('/`\$\{BASE\}([^`?]*)/', $source, $matches);
        $this->assertNotEmpty($matches[1]);
        $normalize = static fn (string $path): string => (string) preg_replace('/\$\{[^}]+\}|\{[^}]+\}/', '{}', $path);

        $registered = array_map(static fn ($operation): string => $normalize((string) $operation->rest?->path), app(OperationRegistry::class)->all());
        foreach (array_unique($matches[1]) as $path) {
            $this->assertContains($normalize($path), $registered, "The UI calls /api/v1{$path}, which no operation serves.");
        }
    }

    #[Test]
    public function every_write_has_its_own_bucket_and_shares_the_web_routes_budget(): void
    {
        $routes = collect(RouteFacade::getRoutes()->getRoutes())->keyBy(static fn (Route $route): string => (string) $route->getName());
        $throttles = static fn (Route $route): array => array_values(array_filter($route->gatherMiddleware(), static fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'throttle:')));

        foreach (app(OperationRegistry::class)->all() as $operation) {
            $api = $routes->get(Operations::ROUTE_PREFIX.$operation->id);
            $this->assertInstanceOf(Route::class, $api);
            if (! $operation->effect->readOnly()) {
                $this->assertContains('throttle:'.Operations::limiter($operation), $throttles($api), "{$operation->id} has a bucket of its own");
                $this->assertNotNull(RateLimiter::limiter((string) Operations::limiter($operation)), "{$operation->id}'s limiter is registered");
            }
            // A session route serving the same operation (named after it) keeps its budget here.
            $web = $routes->get($operation->id);
            if ($web instanceof Route) {
                foreach ($throttles($web) as $throttle) {
                    $this->assertContains($throttle, $throttles($api), "{$operation->id} over /api/v1 keeps the web route's {$throttle}");
                }
            }
        }
    }

    #[Test]
    public function the_scope_catalog_is_the_registry_scopes_plus_the_mcp_connection(): void
    {
        $used = [];
        foreach (app(OperationRegistry::class)->all() as $operation) {
            array_push($used, ...$operation->requirement->scopes);
        }
        $this->assertEqualsCanonicalizing(array_values(array_unique($used)), Scopes::rest());
        $this->assertSame([Scopes::MCP_USE, ...Scopes::rest()], array_keys(Scopes::descriptions()));
        $this->assertSame(Scopes::rest(), config('bherila-auth.oauth_server.resources.rest.scopes'));
        $this->assertNotContains(Scopes::MCP_USE, config('bherila-auth.oauth_server.resources.rest.scopes'));
    }

    #[Test]
    public function the_openapi_document_describes_every_operation(): void
    {
        $document = $this->getJson('/api/openapi.json')->assertOk()->json();

        $this->assertSame('3.1.0', $document['openapi']);
        $this->assertStringEndsWith('/api/v1', $document['servers'][0]['url']);
        $schemes = array_keys($document['components']['securitySchemes'] ?? []);
        $this->assertNotEmpty($schemes);

        $seen = [];
        foreach ($document['paths'] as $path => $methods) {
            foreach ($methods as $method => $definition) {
                if (! is_array($definition) || ! isset($definition['operationId'])) {
                    continue;
                }
                $seen[] = $definition['operationId'];
                $this->assertNotEmpty($definition['responses'], "{$method} {$path} responses");
                foreach ($definition['security'] ?? [] as $alternative) {
                    foreach (array_keys($alternative) as $scheme) {
                        $this->assertContains($scheme, $schemes, "{$method} {$path} references a declared security scheme");
                    }
                }
                preg_match_all('/\{([^}]+)\}/', (string) $path, $matches);
                $declared = array_column(array_filter($definition['parameters'] ?? [], static fn (array $p): bool => $p['in'] === 'path'), 'name');
                $this->assertEqualsCanonicalizing($matches[1], $declared, "{$method} {$path} declares its path parameters");
            }
        }
        $ids = array_map(static fn ($operation): string => $operation->id, app(OperationRegistry::class)->all());
        $this->assertEqualsCanonicalizing(array_values(array_filter($ids, static fn (string $id): bool => ! str_starts_with($id, 'admin.'))), $seen);
        $this->assertStringNotContainsString('/admin/', (string) json_encode($document));

        // Valid JSON, no host-specific literal beyond the configured application URL.
        $this->assertJson((string) json_encode($document));
    }

    #[Test]
    public function context_get_names_the_caller_its_scopes_and_what_is_withheld(): void
    {
        $user = User::factory()->create(['name' => 'Ada Example', 'email' => 'ada@example.test']);
        Passport::actingAs($user, ['lists:read']);

        $response = $this->withToken('test-token')->getJson('/api/v1/context')->assertOk();

        $response->assertJsonPath('data.user.email', 'ada@example.test')
            ->assertJsonPath('data.via', 'token')
            ->assertJsonPath('data.scopes', ['lists:read']);
        $this->assertContains('lists.get', $response->json('data.available'));
        $this->assertNotContains('lists.create', $response->json('data.available'));
        $withheld = array_column((array) $response->json('data.withheld'), 'reason', 'operation');
        $this->assertSame('missing_scope', $withheld['lists.create']);
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    #[Test]
    public function the_website_session_carries_every_rest_scope(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withCredentials()
            ->withUnencryptedCookie((string) config('session.cookie'), 'session')
            ->getJson('/api/v1/context')
            ->assertOk()
            ->assertJsonPath('data.via', 'session');

        $this->assertSame(Scopes::rest(), $response->json('data.scopes'));
        $this->assertSame([], $response->json('data.withheld'));
    }

    #[Test]
    public function a_session_retired_by_a_password_change_cannot_call_the_api(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['password_hash_web' => 'a-hash-from-before-the-change'])
            ->withCredentials()
            ->withUnencryptedCookie((string) config('session.cookie'), 'session')
            ->getJson('/api/v1/context')
            ->assertUnauthorized();
    }

    #[Test]
    public function an_unauthenticated_call_is_challenged_with_the_rest_resource_metadata(): void
    {
        $response = $this->getJson('/api/v1/lists')->assertUnauthorized();

        $this->assertStringContainsString('resource_metadata=', (string) $response->headers->get('WWW-Authenticate'));
        $this->assertStringContainsString('/.well-known/oauth-protected-resource/api/v1"', (string) $response->headers->get('WWW-Authenticate'));

        $this->getJson('/api/v1/client.ts')->assertUnauthorized();
        $this->postJson('/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize'])->assertUnauthorized();
    }

    #[Test]
    public function a_token_without_the_operation_scope_is_refused_with_403(): void
    {
        Passport::actingAs(User::factory()->create(), ['lists:read']);

        $this->withToken('test-token')->postJson('/api/v1/lists', ['title' => 'Birthday', 'occasion' => 'birthday'])
            ->assertForbidden()
            ->assertJsonPath('reason', 'missing_scope')
            ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="lists:write"');
    }

    #[Test]
    public function every_operation_answers_its_output_schema_for_owners_and_guests(): void
    {
        $registry = app(OperationRegistry::class);
        $validator = new SchemaValidator(logger: new NullLogger);
        $failures = [];
        foreach (['owner', 'guest'] as $role) {
            foreach (array_keys(ApiSurfaces::requests()) as $id) {
                DB::beginTransaction();
                try {
                    $f = CensusFixture::seed();
                    $response = ApiSurfaces::call($this, $role === 'owner' ? $f->owner : $f->guest, $id, $f);
                    $status = $response->getStatusCode();
                    $refusal = in_array($status, [403, 422], true) && in_array($id, $role === 'owner' ? self::OWNER_REFUSED : self::GUEST_REFUSED, true);
                    if (! $refusal) {
                        if ($status >= 300) {
                            $failures[] = "{$role} {$id}: HTTP {$status} ".mb_substr((string) $response->getContent(), 0, 300);
                        } else {
                            $wire = json_decode((string) $response->getContent(), flags: JSON_THROW_ON_ERROR);
                            $errors = $validator->validateAgainstJsonSchema($wire, (array) $registry->find($id)?->output);
                            if ($errors !== []) {
                                $failures[] = "{$role} {$id}: ".json_encode($errors);
                            }
                        }
                    }
                } finally {
                    DB::rollBack();
                }
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    #[Test]
    public function an_item_carries_its_details_through_rest(): void
    {
        $f = CensusFixture::seed();
        Passport::actingAs($f->owner, ['lists:read', 'lists:write']);

        $created = $this->withToken('test-token')->postJson('/api/v1/lists/'.$f->list->id.'/items', [
            'name' => 'Rain jacket',
            'specs' => [['name' => 'Size', 'value' => 'M'], ['name' => 'Colour', 'value' => 'Navy']],
        ])->assertCreated()->assertJsonPath('data.specs.1', ['name' => 'Colour', 'value' => 'Navy', 'flexible' => false]);

        $this->withToken('test-token')->getJson('/api/v1/item-detail-suggestions')
            ->assertOk()->assertJsonPath('data.0', ['name' => 'Size', 'values' => ['M']]);

        $this->withToken('test-token')->putJson('/api/v1/items/'.$created->json('data.id'), ['specs' => null])
            ->assertOk()->assertJsonPath('data.specs', []);

        $this->withToken('test-token')->putJson('/api/v1/items/'.$created->json('data.id'), ['specs' => [['name' => 'Size']]])
            ->assertUnprocessable();
    }

    #[Test]
    public function an_item_carries_its_other_options_through_rest_to_guests(): void
    {
        $f = CensusFixture::seed();
        Passport::actingAs($f->owner, ['lists:read', 'lists:write']);

        $created = $this->withToken('test-token')->postJson('/api/v1/lists/'.$f->list->id.'/items', [
            'name' => 'Ski boot dryer that blows warm air',
            'url' => 'https://www.amazon.com/dp/B00SNOWPEA',
            'options' => [
                ['name' => 'DryGuy Force Dry', 'url' => 'https://www.scheels.com/p/force-dry', 'price_estimate_cents' => 4999],
                ['name' => 'Dryguy 4-port', 'url' => 'https://www.ebay.com/itm/1', 'price_estimate_cents' => 3999, 'notes' => 'Used'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.options.0', ['name' => 'DryGuy Force Dry', 'url' => 'https://www.scheels.com/p/force-dry', 'price_estimate_cents' => 4999, 'notes' => null])
            ->assertJsonPath('data.options.1.notes', 'Used');
        $id = (string) $created->json('data.id');

        Passport::actingAs($f->guest, ['lists:read']);
        /** @var list<array{id: string, options: list<array{name: string}>}> $items */
        $items = $this->withToken('test-token')->getJson('/api/v1/lists/'.$f->list->id)->assertOk()->json('data.items');
        $seen = array_values(array_filter($items, fn (array $item): bool => $item['id'] === $id))[0];
        $this->assertSame(['DryGuy Force Dry', 'Dryguy 4-port'], array_column($seen['options'], 'name'));

        Passport::actingAs($f->owner, ['lists:read', 'lists:write']);
        $this->withToken('test-token')->putJson('/api/v1/items/'.$id, ['options' => []])
            ->assertOk()->assertJsonPath('data.options', []);
        $this->withToken('test-token')->putJson('/api/v1/items/'.$id, ['options' => [['url' => 'https://www.ebay.com/itm/1']]])
            ->assertUnprocessable();
    }

    /** Operations a guest is refused: they are the owners'. */
    private const array GUEST_REFUSED = [
        'lists.update', 'lists.archive', 'items.create', 'items.update', 'items.delete', 'items.move_to_already_have', 'items.reorder',
        'already_have.create', 'already_have.update', 'already_have.delete',
        'members.invite', 'members.resend', 'members.update', 'members.remove', 'invites.suggest',
    ];

    #[Test]
    public function a_non_member_gets_404_and_never_learns_the_list_exists(): void
    {
        $f = CensusFixture::seed();
        Passport::actingAs($f->outsider, ['lists:read']);

        $this->withToken('test-token')->getJson('/api/v1/lists/'.$f->list->id)->assertNotFound();
        $this->withToken('test-token')->getJson('/api/v1/lists/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
    }

    #[Test]
    public function client_ts_renders_only_the_callers_operations(): void
    {
        Passport::actingAs(User::factory()->create(), ['lists:read']);

        $response = $this->withToken('test-token')->get('/api/v1/client.ts')->assertOk();

        $this->assertStringStartsWith('application/typescript', (string) $response->headers->get('Content-Type'));
        $source = (string) $response->getContent();
        $this->assertStringContainsString('export interface WishlistClient {', $source);
        $this->assertStringContainsString('export function createWishlistClient(', $source);
        $this->assertStringContainsString('"lists.get"(input: {', $source);
        $this->assertStringContainsString('"/lists/{list}"', $source);
        $this->assertStringNotContainsString('"lists.create"', $source);
    }

    #[Test]
    public function the_mcp_endpoint_refuses_a_rest_token_without_the_connection_scope(): void
    {
        Passport::actingAs(User::factory()->create(), ['lists:read']);

        $this->withToken('test-token')->postJson('/api/v1/mcp', $this->initializePayload())->assertForbidden();
    }

    #[Test]
    public function core_listing_lists_context_get_the_dispatchers_and_each_write(): void
    {
        Passport::actingAs(User::factory()->create(), [Scopes::MCP_USE, ...Scopes::rest()]);

        $names = array_column((array) $this->mcp('tools/list')->assertOk()->json('result.tools'), 'name');

        $this->assertContains('context_get', $names);
        $this->assertContains(CodeMode::SEARCH, $names);
        $this->assertContains(CodeMode::CALL, $names);
        $this->assertContains('lists_create', $names);
        $this->assertContains('claims_claim', $names);
        $this->assertNotContains('lists_get', $names, 'In core listing reads go through call_operation.');
    }

    #[Test]
    public function context_get_works_over_mcp(): void
    {
        Passport::actingAs(User::factory()->create(['email' => 'mcp@example.test']), [Scopes::MCP_USE, 'lists:read']);

        $response = $this->tool('context_get');

        $response->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.data.via', 'mcp')
            ->assertJsonPath('result.structuredContent.data.user.email', 'mcp@example.test')
            ->assertJsonPath('result.structuredContent.data.scopes', ['lists:read']);
    }

    #[Test]
    public function search_operations_finds_reads_and_returns_their_schemas_by_name(): void
    {
        Passport::actingAs(User::factory()->create(), [Scopes::MCP_USE, 'lists:read', 'lists:write']);

        $response = $this->tool(CodeMode::SEARCH, ['query' => 'list']);
        $response->assertJsonPath('result.isError', false);
        $found = array_column((array) $response->json('result.structuredContent.operations'), 'name');
        $this->assertContains('lists_get', $found);
        $this->assertNotContains('lists_create', $found, 'A write is found as its own tool.');
        $this->assertNotContains('notifications_preferences_get', array_column((array) $this->tool(CodeMode::SEARCH)
            ->json('result.structuredContent.operations'), 'name'), 'Only reads this credential can use are found.');

        $this->tool(CodeMode::SEARCH, ['name' => 'lists_get'])
            ->assertJsonCount(1, 'result.structuredContent.operations')
            ->assertJsonPath('result.structuredContent.operations.0.inputSchema.required', ['list'])
            ->assertJsonPath('result.structuredContent.operations.0.outputSchema.required', ['data']);
    }

    #[Test]
    public function call_operation_refuses_writes(): void
    {
        Passport::actingAs(User::factory()->create(), [Scopes::MCP_USE, 'lists:read', 'lists:write']);

        $this->tool(CodeMode::CALL, ['name' => 'lists_create', 'input' => ['title' => 'X', 'occasion' => 'other']])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.structuredContent', ['error' => 'unknown_operation']);
        $this->assertDatabaseMissing('wish_lists', ['title' => 'X']);
    }

    #[Test]
    public function call_operation_runs_a_read_through_its_route_and_explains_a_refusal(): void
    {
        Passport::actingAs(User::factory()->create(['email' => 'fields@example.test']), [Scopes::MCP_USE, 'lists:read']);

        $this->tool(CodeMode::CALL, ['name' => 'context_get'])
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.result.data.via', 'mcp')
            ->assertJsonPath('result.structuredContent.result.data.user.email', 'fields@example.test');

        // Withheld operations are not reachable by name.
        $this->tool(CodeMode::CALL, ['name' => 'notifications_preferences_get'])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.structuredContent', ['error' => 'unknown_operation']);
        // A list the caller is not on is simply not found.
        $this->tool(CodeMode::CALL, ['name' => 'lists_get', 'input' => ['list' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.structuredContent', ['error' => 'read_failed', 'detail' => 'Not found.']);
        // A missing argument is named.
        $missing = $this->tool(CodeMode::CALL, ['name' => 'lists_get', 'input' => (object) []])
            ->assertJsonPath('result.structuredContent.error', 'invalid_input');
        $this->assertStringContainsString('list', (string) $missing->json('result.structuredContent.detail'));
    }

    #[Test]
    public function full_listing_also_lists_every_read_as_its_own_tool(): void
    {
        config(['agent_api.tool_listing' => 'full']);
        Passport::actingAs(User::factory()->create(), [Scopes::MCP_USE, 'lists:read']);

        $names = array_column((array) $this->mcp('tools/list')->assertOk()->json('result.tools'), 'name');

        foreach (['context_get', 'lists_get', 'lists_list', CodeMode::SEARCH, CodeMode::CALL] as $name) {
            $this->assertContains($name, $names);
        }
        $this->assertSame($names, array_unique($names));
    }

    #[Test]
    public function a_json_rpc_batch_is_refused_before_any_of_it_runs(): void
    {
        Passport::actingAs(User::factory()->create(), [Scopes::MCP_USE]);
        $message = ['jsonrpc' => '2.0', 'method' => 'ping'];

        // The bridge's edge refuses every batch (0.7), so one POST is one message.
        $this->withToken('test-token')->postJson('/api/v1/mcp', [['id' => 1, ...$message], ['id' => 2, ...$message]])
            ->assertStatus(400)->assertJsonPath('error.code', -32600);
    }

    #[Test]
    public function the_agent_oauth_server_publishes_both_protected_resources(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/api/v1')->assertOk()
            ->assertJsonPath('resource', rtrim((string) config('app.url'), '/').'/api/v1');
        $mcp = $this->getJson('/.well-known/oauth-protected-resource/api/v1/mcp')->assertOk();
        $this->assertContains(Scopes::MCP_USE, $mcp->json('scopes_supported'));
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJsonPath('code_challenge_methods_supported', ['S256']);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return TestResponse<Response>
     */
    private function tool(string $name, array $arguments = []): TestResponse
    {
        return $this->mcp('tools/call', ['name' => $name, 'arguments' => (object) $arguments])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    private function mcp(string $method, array $params = []): TestResponse
    {
        $initialize = $this->withToken('test-token')->postJson('/api/v1/mcp', $this->initializePayload())->assertOk();
        $headers = ['Mcp-Protocol-Version' => self::PROTOCOL_VERSION];
        $session = $initialize->headers->get('Mcp-Session-Id');
        if (is_string($session) && $session !== '') {
            $headers['Mcp-Session-Id'] = $session;
        }
        $payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method];
        if ($params !== []) {
            $payload['params'] = $params;
        }

        return $this->withToken('test-token')->postJson('/api/v1/mcp', $payload, $headers);
    }

    /** @return array<string, mixed> */
    private function initializePayload(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 0,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'Wishlist tests', 'version' => '1'],
            ],
        ];
    }
}
