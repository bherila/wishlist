<?php

declare(strict_types=1);

namespace App\Api\V1\Http;

use App\Api\V1\Scopes;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\OpenApi\OpenApiDocumentBuilder;
use Bherila\McpLaravelBridge\OpenApi\OpenApiSettings;
use Illuminate\Http\JsonResponse;

/** GET /api/openapi.json: the REST contract, generated from the operation registry. */
final class OpenApiController
{
    public static function builder(OperationRegistry $registry): OpenApiDocumentBuilder
    {
        return new OpenApiDocumentBuilder($registry, new OpenApiSettings(
            title: 'Wishlist API',
            version: '1',
            serverUrl: (string) config('bherila-auth.oauth_server.resource', rtrim((string) config('app.url'), '/').'/api/v1'),
            authorizationUrl: config('bherila-auth.oauth_server.authorization_endpoint'),
            tokenUrl: config('bherila-auth.oauth_server.token_endpoint'),
            scopes: Scopes::descriptions(),
            apiTokens: false,
            connectionScopes: [Scopes::MCP_USE],
        ));
    }

    public function __invoke(OperationRegistry $registry): JsonResponse
    {
        // Public documentation never advertises administrative operations. Authenticated
        // administrators discover their available tools through MCP and client.ts.
        $public = (new OperationRegistry)->register(...array_values(array_filter($registry->all(), static fn ($operation): bool => ! str_starts_with($operation->id, 'admin.'))));

        return new JsonResponse(self::builder($public)->full(), 200, ['Cache-Control' => 'public, max-age=300'], JSON_UNESCAPED_SLASHES);
    }
}
