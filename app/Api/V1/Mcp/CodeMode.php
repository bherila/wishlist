<?php

declare(strict_types=1);

namespace App\Api\V1\Mcp;

use App\Api\V1\Schema;
use App\Api\V1\TypeScript\TypeScriptSignature;
use Bherila\McpLaravelBridge\Capabilities\AvailabilityReport;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;

/**
 * Code mode: instead of listing every operation as a tool, the server lists a core set
 * (context_get and every write) plus two dispatchers. search_operations finds operations
 * and returns their TypeScript declarations; call_operation runs a read by name. Writes
 * are never run through call_operation, so a client can show each write's own
 * annotations and ask before it runs.
 *
 * execute_code goes one step further (Cloudflare's "code mode"): the agent writes JavaScript
 * that calls the reads as `api.<tool>(input)`, typed by search_operations' declarations, and
 * gets back only what the code returns, so chaining ten reads is one round trip and none of
 * the intermediate results passes through the model. It runs in a sandbox ({@see CodeSandbox})
 * and reaches reads only, under the same checks as call_operation.
 *
 * MCP_TOOL_LISTING=full lists every operation as its own tool as well.
 */
final class CodeMode
{
    public const string SEARCH = 'search_operations';

    public const string CALL = 'call_operation';

    public const string EXECUTE = 'execute_code';

    public const int MAX_LIMIT = 20;

    public const int DEFAULT_LIMIT = 8;

    public const int MAX_FIELDS = 50;

    /** Always listed, whatever the listing. */
    public const array CORE_READS = ['context.get'];

    public static function coreListing(): bool
    {
        return config('agent_api.tool_listing') !== 'full';
    }

    /** Whether an operation gets its own entry in tools/list. */
    public static function lists(Operation $operation): bool
    {
        return ! self::coreListing()
            || ! $operation->effect->readOnly()
            || in_array($operation->id, self::CORE_READS, true);
    }

    /**
     * @param  list<string>  $names
     * @return list<array<string, mixed>>
     */
    public static function search(OperationRegistry $registry, AvailabilityReport $report, ?string $query, array $names, bool $types): array
    {
        $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim((string) $query))) ?: [], static fn (string $word): bool => $word !== ''));
        $matches = [];
        foreach ($report->available as $operation) {
            $tool = (string) $operation->mcpName();
            if ($names !== []) {
                if (! in_array($operation->id, $names, true) && ! in_array($tool, $names, true)) {
                    continue;
                }
            } else {
                $haystack = mb_strtolower($operation->id.' '.$tool.' '.$operation->title.' '.$operation->description);
                foreach ($words as $word) {
                    if (! str_contains($haystack, $word)) {
                        continue 2;
                    }
                }
            }

            $read = $operation->effect->readOnly();
            $matches[] = [
                'name' => $operation->id,
                'tool' => $tool,
                'title' => $operation->title,
                'summary' => $operation->description,
                'effect' => $read ? 'read' : 'write',
                'call' => $read && ! self::lists($operation) ? 'call_operation' : 'tool',
                'rest' => $operation->rest === null ? null : strtoupper($operation->rest->method).' /api/v1'.$operation->rest->path,
                'typescript' => $types && is_array($operation->input)
                    ? TypeScriptSignature::declaration($tool, $operation->description, $operation->input, is_array($operation->output) ? $operation->output : null)
                    : null,
            ];
        }
        usort($matches, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return $matches;
    }

    /** @return array<string, mixed> */
    public static function searchInput(): array
    {
        return Schema::object([
            'query' => Schema::string(200, 'Keywords; every word must match the name, title or description. Empty with no names: every operation.'),
            'names' => Schema::list(Schema::string(100), self::MAX_LIMIT, 'Exact operation names (lists.get) or tool names (lists_get).'),
            'types' => Schema::boolean('Include each match\'s TypeScript declaration. Defaults to true.'),
            'limit' => Schema::integer('How many matches to return. Defaults to '.self::DEFAULT_LIMIT.'.', 1, self::MAX_LIMIT),
        ]);
    }

    /** @return array<string, mixed> */
    public static function searchOutput(): array
    {
        return Schema::object([
            'operations' => Schema::list(Schema::object([
                'name' => Schema::string(100),
                'tool' => Schema::string(100),
                'title' => Schema::string(200),
                'summary' => Schema::string(2000),
                'effect' => Schema::enum(['read', 'write']),
                'call' => Schema::enum(['tool', 'call_operation'], 'tool: call it by its tool name; call_operation: pass its name and arguments to call_operation.'),
                'rest' => Schema::string(200, 'The REST route serving it.', nullable: true),
                'typescript' => Schema::string(20_000, nullable: true),
            ], ['name', 'tool', 'title', 'summary', 'effect', 'call', 'rest', 'typescript']), self::MAX_LIMIT),
            'total' => Schema::integer(),
            'returned' => Schema::integer(),
            'truncated' => Schema::boolean(),
            'listing' => Schema::enum(['core', 'full'], 'core: tools/list names context_get and the writes; reach other reads through call_operation.'),
        ], ['operations', 'total', 'returned', 'truncated', 'listing']);
    }

    /** @return array<string, mixed> */
    public static function callInput(): array
    {
        return Schema::object([
            'name' => Schema::string(100, 'The read operation, as search_operations names it, for example lists.get.', min: 1),
            'arguments' => ['type' => 'object', 'description' => 'The operation\'s own arguments, as its input type declares them.', 'maxProperties' => 50],
            'fields' => Schema::list(Schema::string(100), self::MAX_FIELDS, 'Return only these fields of the result\'s data (of each row, for a list). Omit for the whole result.'),
        ], ['name']);
    }

    /** @return array<string, mixed> */
    public static function callOutput(): array
    {
        return Schema::object([
            'operation' => Schema::string(100),
            'result' => ['description' => 'The operation\'s `data`, narrowed to `fields` when given (each row, for a list).'],
            'fields' => ['anyOf' => [Schema::list(Schema::string(100), self::MAX_FIELDS), ['type' => 'null']]],
            'missing_fields' => Schema::list(Schema::string(100), self::MAX_FIELDS, 'Requested fields the result does not have.'),
        ], ['operation', 'result', 'fields', 'missing_fields']);
    }

    /** @return array<string, mixed> */
    public static function executeInput(): array
    {
        return Schema::object([
            'code' => Schema::string((int) config('agent_api.code_execution.max_code_chars', 20_000), 'JavaScript: the body of an async function, or an async arrow function. Call reads as `await api.<tool>(input)` (for example `api.lists_list({})`), typed as search_operations declares them; `await api.call(name, input)` takes an operation name. `return` the JSON value you want back; console.log lines come back too. No network, timers, modules or filesystem; writes are not reachable.', min: 1),
        ], ['code']);
    }

    /** @return array<string, mixed> */
    public static function executeOutput(): array
    {
        return Schema::object([
            'result' => ['description' => 'What the code returned, as JSON (null when it returned nothing).'],
            'logs' => Schema::list(Schema::string(20_000), 10_000, 'console.log output, one entry per call.'),
            'logs_truncated' => Schema::boolean(),
            'calls' => Schema::integer('How many operations the code called.'),
        ], ['result', 'logs', 'logs_truncated', 'calls']);
    }
}
