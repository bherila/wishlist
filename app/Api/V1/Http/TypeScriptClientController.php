<?php

declare(strict_types=1);

namespace App\Api\V1\Http;

use App\Api\V1\Auth\ApiPrincipalResolver;
use App\Api\V1\TypeScript\TypeScriptClient;
use Bherila\McpLaravelBridge\Capabilities\Availability;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** GET /api/v1/client.ts: a typed client for the operations this caller can use. */
final class TypeScriptClientController
{
    public function __invoke(Request $request, ApiPrincipalResolver $principals, Availability $availability): Response
    {
        $available = $availability->evaluate($principals->principal($request))->available;

        return response(TypeScriptClient::render($available), 200, [
            'Content-Type' => 'application/typescript; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
