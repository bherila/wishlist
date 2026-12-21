<?php

declare(strict_types=1);

namespace App\Api\V1\Mcp;

use Bherila\McpLaravelBridge\CodeMode\HybridTools;
use Bherila\McpLaravelBridge\CodeMode\QuickJsRunner;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Code mode: instead of listing every operation as a tool, the server lists a core set
 * (context_get and every write) plus the bridge's shared read tools. search_operations finds
 * reads and returns their schemas, call_operation runs one, and execute_code runs an agent's
 * JavaScript that chains them and returns only what it computed. Writes are never reachable
 * through these, so a client can show each write's own annotations and ask before it runs.
 *
 * The tools, the access checks on every read and the sandbox are
 * {@see HybridTools}; this class holds Wishlist's settings
 * for them. MCP_TOOL_LISTING=full lists every read as its own tool as well.
 */
final class CodeMode
{
    public const string SEARCH = 'search_operations';

    public const string CALL = 'call_operation';

    public const string EXECUTE = 'execute_code';

    /** Always listed, whatever the listing. */
    public const array CORE_READS = ['context.get'];

    private static string|false|null $node = null;

    public static function coreListing(): bool
    {
        return config('agent_api.tool_listing') !== 'full';
    }

    public static function executionEnabled(): bool
    {
        return (bool) config('agent_api.code_execution.enabled');
    }

    /** The node binary, or null. FPM may run with an empty PATH (clear_env), so common directories are searched too. */
    public static function node(): ?string
    {
        $configured = config('agent_api.code_execution.node_binary');
        if (is_string($configured) && $configured !== '') {
            return is_executable($configured) ? $configured : null;
        }
        if (self::$node === null) {
            self::$node = (new ExecutableFinder)->find('node', null, ['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin']) ?? false;
        }

        return self::$node === false ? null : self::$node;
    }

    /** What runs execute_code, or null when it is turned off or this server cannot run it. */
    public static function runner(): ?QuickJsRunner
    {
        $node = self::executionEnabled() ? self::node() : null;
        if ($node === null) {
            return null;
        }
        $runner = new QuickJsRunner(
            node: $node,
            calls: (int) config('agent_api.code_execution.max_calls', 50),
            wallMs: (int) config('agent_api.code_execution.timeout_seconds', 10) * 1_000,
            cpuMs: (int) config('agent_api.code_execution.cpu_ms', 2_000),
            memoryMiB: (int) config('agent_api.code_execution.memory_mb', 64),
            outputBytes: (int) config('agent_api.code_execution.max_result_bytes', 200_000),
            logBytes: (int) config('agent_api.code_execution.max_log_bytes', 20_000),
        );

        return $runner->available() ? $runner : null;
    }
}
