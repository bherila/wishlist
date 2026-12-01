<?php

/*
 * The agent API: REST at /api/v1, OpenAPI at /api/openapi.json, MCP at /api/v1/mcp.
 * The operations themselves are declared in App\Api\V1\Operations.
 */
return [
    // Explicit application policy: trust current provider administrators for owner-side
    // setup of another person's lists. The provider must separately opt this client in.
    'provider_administration_enabled' => (bool) env('WISHLIST_PROVIDER_ADMINISTRATION_ENABLED', false),
    'mcp_enabled' => (bool) env('MCP_ENABLED', true),

    // core (default): tools/list names context_get, search_operations, call_operation and
    // every write; other reads are reached through call_operation. full: every operation
    // is also its own tool.
    'tool_listing' => env('MCP_TOOL_LISTING', 'core') === 'full' ? 'full' : 'core',

    'mcp_max_body_bytes' => 262_144,
    'mcp_max_response_bytes' => 1_048_576,
    'mcp_session_ttl_seconds' => 1_800,

    // Browser origins allowed to call /api/v1/mcp (comma-separated, exact origins).
    // Native clients send no Origin and are unaffected.
    'mcp_allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_ALLOWED_ORIGINS', ''))))),

    // Deployment flags operations may require (none yet).
    'flags' => [],
];
