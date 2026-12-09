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

    // MCP execute_code ("code mode"): an agent's JavaScript chains read operations in a
    // QuickJS sandbox (App\Api\V1\Mcp\CodeSandbox) and returns only what it computed. Needs
    // node and the runner built by `pnpm run build:sandbox`; listed only when both are present.
    'code_execution' => [
        'enabled' => (bool) env('MCP_CODE_EXECUTION_ENABLED', true),
        // Absolute path; empty searches PATH and /usr/bin, /usr/local/bin, /opt/homebrew/bin.
        'node_binary' => env('MCP_CODE_NODE_BINARY'),
        'timeout_seconds' => 10,
        'cpu_ms' => 2_000,
        'memory_mb' => 64,
        'max_calls' => 50,
        'max_code_chars' => 20_000,
        'max_result_bytes' => 200_000,
        'max_log_bytes' => 20_000,
    ],

    // Deployment flags operations may require (none yet).
    'flags' => [],
];
