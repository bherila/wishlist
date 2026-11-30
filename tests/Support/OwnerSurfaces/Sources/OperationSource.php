<?php

namespace Tests\Support\OwnerSurfaces\Sources;

use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Tests\Support\OwnerSurfaces\SurfaceSource;

/**
 * Every operation in the API/MCP registry: "operation:<id>". Each is one REST route and
 * one MCP tool (or a call_operation target) that runs that same route, so probing the
 * operation over REST covers both.
 */
final class OperationSource implements SurfaceSource
{
    public function discover(): array
    {
        return array_map(static fn ($operation): string => 'operation:'.$operation->id, app(OperationRegistry::class)->all());
    }
}
