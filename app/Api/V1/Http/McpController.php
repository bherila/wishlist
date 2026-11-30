<?php

declare(strict_types=1);

namespace App\Api\V1\Http;

use App\Api\V1\Mcp\McpServerFactory;
use Bherila\McpLaravelBridge\Http\SdkMiddlewareProfile;
use Bherila\McpLaravelBridge\Http\StreamableHttpResponder;
use Bherila\McpLaravelBridge\Mcp\CredentialSessionNamespace;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class McpController
{
    public function __invoke(Request $request, McpServerFactory $servers, StreamableHttpResponder $responder): Response
    {
        if (! (bool) config('agent_api.mcp_enabled', true)) {
            return response()->json(['message' => 'The MCP service is unavailable.'], Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '60']);
        }

        return $responder->run(
            request: $request,
            server: $servers->make($request),
            middleware: SdkMiddlewareProfile::forHardenedLaravelEdge(),
            maxBodyBytes: (int) config('agent_api.mcp_max_body_bytes', 262_144),
            // Each protocol session is bound to the credential that opened it.
            principal: CredentialSessionNamespace::principal($request),
        );
    }
}
