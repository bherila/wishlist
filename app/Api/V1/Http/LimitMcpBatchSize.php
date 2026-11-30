<?php

declare(strict_types=1);

namespace App\Api\V1\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuse a JSON-RPC batch larger than `agent_api.mcp_max_batch_size` before any of it
 * runs. The SDK accepts batches of up to a hundred messages and runs each, while the
 * route's throttle counts one POST; the SDK's message factory takes no smaller size, so
 * the bound is held here, before the SDK reads the body. A single message, and a batch
 * within the bound, pass through untouched.
 */
final class LimitMcpBatchSize
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST')) {
            return $next($request);
        }

        $body = ltrim((string) $request->getContent());
        if (! str_starts_with($body, '[')) {
            return $next($request);
        }

        $messages = json_decode($body, true);
        $max = max(1, (int) config('agent_api.mcp_max_batch_size', 10));
        if (! is_array($messages) || ! array_is_list($messages) || count($messages) <= $max) {
            return $next($request);
        }

        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => [
                'code' => -32600,
                'message' => sprintf('JSON-RPC batch size %d exceeds the maximum allowed batch size of %d.', count($messages), $max),
            ],
        ], Response::HTTP_BAD_REQUEST);
    }
}
