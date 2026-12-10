<?php

namespace Tests\Feature\Api;

use App\Api\V1\Mcp\CodeMode;
use App\Api\V1\Mcp\CodeSandbox;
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
 * execute_code, Cloudflare's "code mode": an agent's JavaScript chains reads in a QuickJS sandbox
 * and only what it returns comes back. Needs node and `pnpm run build:sandbox`; the MariaDB CI
 * job, which has neither, excludes the group.
 */
#[Group('sandbox')]
final class CodeExecutionTest extends TestCase
{
    use RefreshDatabase;

    private CensusFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(CodeSandbox::available(), 'Build the runner with `pnpm run build:sandbox` (and install node).');
        $this->f = CensusFixture::seed();
    }

    public function test_code_chains_reads_and_returns_only_what_it_computed(): void
    {
        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'lists:read']);
        $this->assertContains(CodeMode::EXECUTE, array_column((array) $this->mcp('tools/list')->json('result.tools'), 'name'));

        $response = $this->tool(CodeMode::EXECUTE, ['code' => <<<'JS'
            const { data } = await api.lists_list({});
            const names = [];
            for (const list of data.shared) {
              const detail = await api.call('lists.get', { list: list.id });
              names.push(...detail.data.items.map((item) => item.name));
            }
            console.log('lists', data.shared.length);
            return { names: names.sort() };
            JS]);

        $response->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.calls', 2)
            ->assertJsonPath('result.structuredContent.logs', ['lists 1']);
        $this->assertContains(CensusFixture::CANARY_ITEM, $response->json('result.structuredContent.result.names'));

        // Cloudflare's form, an async arrow function, works too.
        $this->tool(CodeMode::EXECUTE, ['code' => 'async () => (await api.context_get({})).data.via'])
            ->assertJsonPath('result.structuredContent.result', 'mcp');
        // Objects keep their shape: an empty or numeric-keyed object is not a list.
        $this->assertStringContainsString('"result":{"empty":{},"indexed":{"0":"a","1":"b"},"list":[]}',
            (string) $this->tool(CodeMode::EXECUTE, ['code' => 'return { empty: {}, indexed: { 0: "a", 1: "b" }, list: [] };'])->getContent());

        // A body may start with a helper declaration; only a lone expression is called.
        $this->tool(CodeMode::EXECUTE, ['code' => 'async function via() { return (await api.context_get({})).data.via; } return await via();'])
            ->assertJsonPath('result.structuredContent.result', 'mcp');
    }

    public function test_an_owners_code_sees_only_the_owner_view(): void
    {
        Passport::actingAs($this->f->owner, [Scopes::MCP_USE, 'lists:read']);

        $response = $this->tool(CodeMode::EXECUTE, ['code' => 'return await api.lists_get({ list: '.json_encode($this->f->list->id).' });']);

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
            const errors = [];
            for (const attempt of [
              () => api.lists_create({ title: 'X', occasion: 'other' }),
              () => api.call('lists.create', { title: 'X', occasion: 'other' }),
              () => api.call('notifications.preferences.get', {}),
              () => api.call('lists.get', { list: '01ARZ3NDEKTSV4RRFFQ69G5FAV' }),
            ]) {
              try { await attempt(); errors.push('ran'); } catch (error) { errors.push(String(error.message)); }
            }
            return { errors, globals: [typeof require, typeof process, typeof fetch, typeof setTimeout] };
            JS])
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.result.errors', [
                'not a function',
                'lists.create changes data, so it is not run through execute_code. Call the lists_create tool itself, so your client can confirm it.',
                'There is no operation named notifications.preferences.get available to you. Use search_operations to find one.',
                'Not found.',
            ])
            ->assertJsonPath('result.structuredContent.result.globals', ['undefined', 'undefined', 'undefined', 'undefined']);
        $this->assertSame($lists, WishList::query()->count(), 'Nothing was created.');
    }

    public function test_limits_end_a_run_with_a_message_and_its_console_output(): void
    {
        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'lists:read']);
        config(['agent_api.code_execution.cpu_ms' => 300, 'agent_api.code_execution.max_calls' => 3, 'agent_api.code_execution.max_result_bytes' => 1_000]);

        $this->tool(CodeMode::EXECUTE, ['code' => 'console.log("started"); while (true) {}'])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', "The code ran past its time limit.\n\nconsole output:\nstarted");
        // The limit is wall-clock time. The finite runs below take a few hundred milliseconds
        // on a busy parallel runner, so they get the default limit, not the one just tripped.
        config(['agent_api.code_execution.cpu_ms' => 2_000]);
        // Empty lines count too: 20 KB of console output is at most 5,000 entries.
        $this->tool(CodeMode::EXECUTE, ['code' => 'for (let i = 0; i < 20000; i++) console.log(); return 1;'])
            ->assertJsonPath('result.structuredContent.logs_truncated', true)
            ->assertJsonCount(5_000, 'result.structuredContent.logs');
        $this->tool(CodeMode::EXECUTE, ['code' => 'const a = []; for (;;) a.push(new Array(100000).fill(1));'])
            ->assertJsonPath('result.content.0.text', 'InternalError: out of memory');
        $this->tool(CodeMode::EXECUTE, ['code' => 'for (let i = 0; i < 5; i++) await api.context_get({});'])
            ->assertJsonPath('result.content.0.text', 'Error: This run already made 3 operation calls, the most one run may make.');
        $this->tool(CodeMode::EXECUTE, ['code' => 'return "x".repeat(2000);'])
            ->assertJsonPath('result.isError', true);
        $this->tool(CodeMode::EXECUTE, ['code' => 'return ('])
            ->assertJsonPath('result.isError', true);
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
