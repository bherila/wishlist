<?php

declare(strict_types=1);

namespace App\Api\V1\Mcp;

use Closure;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Runs an agent's JavaScript for MCP `execute_code` (Cloudflare's "code mode"): the code chains
 * read operations and returns only what it computed, so a model makes one call instead of many
 * and never reads the intermediate results.
 *
 * The code runs in QuickJS (WebAssembly) inside a short-lived node process
 * (resources/sandbox/runner.ts). The process gets an empty environment, so none of the
 * application's secrets, and node's permission model lets it read only the runner itself. The
 * code's only way out is `api.<tool>(input)`: each becomes a call line on stdout, which this
 * class answers through $call, as the caller, under the same checks as call_operation.
 */
final class CodeSandbox
{
    private static string|false|null $node = null;

    public static function runner(): string
    {
        return resource_path('sandbox/dist/runner.mjs');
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

    public static function enabled(): bool
    {
        return (bool) config('agent_api.code_execution.enabled');
    }

    public static function available(): bool
    {
        return self::enabled() && is_file(self::runner()) && self::node() !== null;
    }

    /**
     * @param  list<array{name: string, tool: string}>  $operations  the reads the code may call
     * @param  Closure(string, array<string, mixed>): (array{ok: true, result: array<string, mixed>}|array{ok: false, error: string})  $call
     * @return array{ok: bool, result: mixed, error: ?string, logs: list<string>, logs_truncated: bool, calls: int}
     */
    public function run(string $code, array $operations, Closure $call): array
    {
        $limits = (array) config('agent_api.code_execution');
        $maxCalls = (int) ($limits['max_calls'] ?? 50);
        $maxResult = (int) ($limits['max_result_bytes'] ?? 200_000);
        $maxLogs = (int) ($limits['max_log_bytes'] ?? 20_000);
        $outcome = ['ok' => false, 'result' => null, 'error' => null, 'logs' => [], 'logs_truncated' => false, 'calls' => 0];

        $node = self::node();
        if (! self::enabled() || $node === null || ! is_file(self::runner())) {
            return ['error' => 'Code execution is not available on this server.'] + $outcome;
        }

        $process = proc_open(
            [$node, '--permission', '--allow-fs-read='.self::runner(), '--max-old-space-size=96', self::runner()],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(self::runner()),
            ['LANG' => 'C.UTF-8'],
        );
        if (! is_resource($process)) {
            return ['error' => 'The sandbox could not start.'] + $outcome;
        }

        [$stdin, $stdout, $stderr] = $pipes;
        $deadline = microtime(true) + (float) ($limits['timeout_seconds'] ?? 10);
        $stderrText = '';
        $buffer = '';
        $done = null;

        try {
            self::write($stdin, [
                'code' => $code,
                'operations' => $operations,
                'limits' => [
                    'cpu_ms' => (int) ($limits['cpu_ms'] ?? 2_000),
                    'memory_bytes' => (int) ($limits['memory_mb'] ?? 64) * 1_048_576,
                    'max_log_bytes' => $maxLogs,
                ],
            ]);
            stream_set_blocking($stdout, false);
            stream_set_blocking($stderr, false);

            while ($done === null) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    return ['error' => 'The code ran past its time limit.'] + $outcome;
                }
                $read = [$stdout, $stderr];
                $write = null;
                $except = null;
                if (stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1) * 1_000_000)) === false) {
                    break;
                }
                foreach ($read as $stream) {
                    $chunk = (string) fread($stream, 65_536);
                    if ($stream === $stderr) {
                        $stderrText = substr($stderrText.$chunk, 0, 4_096);

                        continue;
                    }
                    $buffer .= $chunk;
                    if (strlen($buffer) > 4 * ($maxResult + $maxLogs) + 1_048_576) {
                        return ['error' => 'The code produced too much output.'] + $outcome;
                    }
                }

                while (($newline = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $newline);
                    $buffer = substr($buffer, $newline + 1);
                    $message = json_decode($line, true);
                    if (! is_array($message)) {
                        continue;
                    }
                    if (($message['type'] ?? null) === 'done') {
                        $done = $message;
                        break;
                    }
                    if (($message['type'] ?? null) === 'call') {
                        $outcome['calls']++;
                        $input = $message['input'] ?? [];
                        $reply = match (true) {
                            $outcome['calls'] > $maxCalls => ['ok' => false, 'error' => sprintf('This run already made %d operation calls, the most one run may make.', $maxCalls)],
                            ! is_string($message['name'] ?? null) => ['ok' => false, 'error' => 'An operation name is required.'],
                            ! is_array($input) || ($input !== [] && array_is_list($input)) => ['ok' => false, 'error' => 'An operation\'s input must be an object.'],
                            default => $call($message['name'], $input),
                        };
                        self::write($stdin, $reply);
                    }
                }

                if ($done === null && feof($stdout)) {
                    break;
                }
            }
        } catch (JsonException) {
            return ['error' => 'An operation returned a result the sandbox cannot read.'] + $outcome;
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($process, 9);
            proc_close($process);
        }

        if ($done === null) {
            report(new RuntimeException('The code sandbox exited without an answer: '.trim($stderrText)));

            return ['error' => 'The sandbox stopped without an answer.'] + $outcome;
        }

        $outcome['logs'] = array_values(array_filter((array) ($done['logs'] ?? []), is_string(...)));
        $outcome['logs_truncated'] = ($done['logs_truncated'] ?? false) === true;
        if (($done['ok'] ?? false) !== true) {
            return ['error' => is_string($done['error'] ?? null) ? $done['error'] : 'The code failed.'] + $outcome;
        }

        $result = $done['result'] ?? null;
        if (is_string($result) && strlen($result) > $maxResult) {
            return ['error' => sprintf('The result is %d bytes, more than the %d one run may return. Return less: pick the fields you need, or summarize in the code.', strlen($result), $maxResult)] + $outcome;
        }

        // Objects stay objects: decoded to arrays, {} and {"0": ...} would go back out as lists.
        return ['ok' => true, 'result' => is_string($result) ? json_decode($result, false) : null] + $outcome;
    }

    /**
     * @param  resource  $stream
     * @param  array<string, mixed>  $message
     *
     * @throws JsonException
     */
    private static function write($stream, array $message): void
    {
        // A runner that already exited is noticed by the read loop; a broken pipe is not an error here.
        @fwrite($stream, json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        @fflush($stream);
    }
}
