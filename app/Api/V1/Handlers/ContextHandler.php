<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Api\V1\Auth\ApiPrincipalResolver;
use Bherila\McpLaravelBridge\Capabilities\Availability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** context.get: the caller, the scopes this credential carries and what it cannot reach. */
final class ContextHandler extends Handler
{
    public function show(Request $request, ApiPrincipalResolver $principals, Availability $availability): JsonResponse
    {
        $principal = $principals->principal($request);
        $user = $principal->user;
        $report = $availability->evaluate($principal);

        return new JsonResponse(['data' => [
            'user' => ['id' => (int) $user?->getKey(), 'name' => (string) $user?->name, 'email' => (string) $user?->email],
            'via' => $principal->via,
            'scopes' => $principal->scopes,
            'available' => $report->availableIds(),
            'withheld' => array_values(array_map(static fn ($withheld): array => [
                'operation' => $withheld->operationId,
                'reason' => $withheld->reason->value,
                'detail' => $withheld->detail,
            ], array_filter($report->withheld, static fn ($withheld): bool => ! str_starts_with($withheld->operationId, 'admin.')))),
        ]]);
    }
}
