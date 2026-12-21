<?php

namespace Tests\Feature\Api;

use App\Api\V1\Mcp\CodeMode;
use App\Api\V1\Scopes;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

/**
 * execute_code: an agent's JavaScript chains reads in the bridge's QuickJS sandbox and only what
 * it returns comes back. Needs node; the MariaDB CI job, which sets none up, excludes the group.
 */
#[Group('sandbox')]
final class CodeExecutionTest extends TestCase
{
    use RefreshDatabase;

    private CensusFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertNotNull(CodeMode::runner(), 'Install node 22.13+ or 24.');
        $this->f = CensusFixture::seed();
    }

    public function test_code_chains_reads_and_returns_only_what_it_computed(): void
    {
        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'lists:read']);
        $this->assertContains(CodeMode::EXECUTE, array_column((array) $this->mcp('tools/list')->json('result.tools'), 'name'));

        $response = $this->tool(CodeMode::EXECUTE, ['code' => <<<'JS'
            () => {
              const { data } = api.call('lists_list');
              const names = [];
              for (const list of data.shared) {
                names.push(...api.call('lists_get', { list: list.id }).data.items.map((item) => item.name));
              }
              console.log('lists', data.shared.length);
              return { names: names.sort() };
            }
            JS]);

        $response->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.calls', 2)
            ->assertJsonPath('result.structuredContent.logs', ['lists 1']);
        $this->assertContains(CensusFixture::CANARY_ITEM, $response->json('result.structuredContent.result.names'));

        // An async function may await each call.
        $this->tool(CodeMode::EXECUTE, ['code' => 'async () => (await api.call("context_get")).data.via'])
            ->assertJsonPath('result.structuredContent.result', 'mcp');
        // Objects keep their shape: an empty or numeric-keyed object is not a list.
        $this->assertStringContainsString('"result":{"empty":{},"indexed":{"0":"a","1":"b"},"list":[]}',
            (string) $this->tool(CodeMode::EXECUTE, ['code' => '() => ({ empty: {}, indexed: { 0: "a", 1: "b" }, list: [] })'])->getContent());
    }

    public function test_an_owners_code_sees_only_the_owner_view(): void
    {
        Passport::actingAs($this->f->owner, [Scopes::MCP_USE, 'lists:read']);

        $response = $this->tool(CodeMode::EXECUTE, ['code' => '() => api.call("lists_get", { list: '.json_encode($this->f->list->id).' })']);

        $response->assertJsonPath('result.isError', false);
        $text = (string) json_encode($response->json('result.structuredContent.result'));
        $this->assertStringContainsString(CensusFixture::CANARY_ITEM, $text);
        foreach (CensusFixture::FORBIDDEN_PATTERNS as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $text);
        }
    }

    public function test_writes_and_withheld_operations_are_out_of_reach(): void
    {
        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'lists:read', 'lists:write']);
        $lists = WishList::query()->count();

        $this->tool(CodeMode::EXECUTE, ['code' => <<<'JS'
            () => {
              const errors = [
                ['lists_create', { title: 'X', occasion: 'other' }],
                ['notifications_preferences_get', {}],
                ['lists_get', { list: '01ARZ3NDEKTSV4RRFFQ69G5FAV' }],
              ].map(([name, input]) => {
                try { api.call(name, input); return 'ran'; } catch (error) { return error.message; }
              });
              return { errors, globals: [typeof require, typeof process, typeof fetch, typeof setTimeout] };
            }
            JS])
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.result.errors', ['unknown_operation', 'unknown_operation', 'read_failed: Not found.'])
            ->assertJsonPath('result.structuredContent.result.globals', ['undefined', 'undefined', 'undefined', 'undefined']);
        $this->assertSame($lists, WishList::query()->count(), 'Nothing was created.');
    }

    public function test_wishlists_limits_reach_the_sandbox_and_a_failed_run_says_why(): void
    {
        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'lists:read']);
        config(['agent_api.code_execution.cpu_ms' => 300, 'agent_api.code_execution.max_calls' => 3,
            'agent_api.code_execution.max_result_bytes' => 1_000, 'agent_api.code_execution.max_log_bytes' => 40]);

        $this->tool(CodeMode::EXECUTE, ['code' => '() => { console.log("started"); while (true) {} }'])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.structuredContent.error', 'time_limit')
            ->assertJsonPath('result.structuredContent.logs', ['started']);
        // The finite runs below take a few hundred milliseconds on a busy parallel runner, so
        // they get the default limit, not the one just tripped.
        config(['agent_api.code_execution.cpu_ms' => 2_000]);
        $this->tool(CodeMode::EXECUTE, ['code' => '() => { for (let i = 0; i < 20000; i++) console.log(); return 1 }'])
            ->assertJsonPath('result.structuredContent.logs_truncated', true)
            ->assertJsonCount(10, 'result.structuredContent.logs');
        $this->tool(CodeMode::EXECUTE, ['code' => '() => { const a = []; for (;;) a.push(new Array(100000).fill(1)) }'])
            ->assertJsonPath('result.structuredContent.error', 'memory_limit');
        $this->tool(CodeMode::EXECUTE, ['code' => '() => { for (let i = 0; i < 5; i++) api.call("context_get") }'])
            ->assertJsonPath('result.structuredContent.error', 'call_limit');
        $this->tool(CodeMode::EXECUTE, ['code' => '() => "x".repeat(2000)'])
            ->assertJsonPath('result.structuredContent.error', 'byte_limit');
        $broken = $this->tool(CodeMode::EXECUTE, ['code' => "() => {\n  return undefined.name\n}"])
            ->assertJsonPath('result.structuredContent.error', 'script_failed');
        $this->assertStringContainsString('(line 2)', (string) $broken->json('result.structuredContent.detail'));
    }

    public function test_it_is_not_listed_when_turned_off(): void
    {
        config(['agent_api.code_execution.enabled' => false]);
        Passport::actingAs(User::factory()->create(), [Scopes::MCP_USE, 'lists:read']);

        $this->assertNotContains(CodeMode::EXECUTE, array_column((array) $this->mcp('tools/list')->json('result.tools'), 'name'));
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
        $initialize = $this->withToken('test-token')->postJson('/api/v1/mcp', [
            'jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Wishlist tests', 'version' => '1']],
        ])->assertOk();
        $headers = ['Mcp-Protocol-Version' => '2025-06-18'];
        $session = $initialize->headers->get('Mcp-Session-Id');
        if (is_string($session) && $session !== '') {
            $headers['Mcp-Session-Id'] = $session;
        }

        return $this->withToken('test-token')->postJson('/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, ...($params === [] ? [] : ['params' => $params])], $headers);
    }
}
