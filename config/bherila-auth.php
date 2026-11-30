<?php

use App\Api\V1\Scopes;
use BWH\Auth\OAuth\Server\AgentOAuthServer;

/*
 * Only the keys this application overrides; bherila/auth-laravel merges the rest from its
 * own config/bherila-auth.php (vendor/bherila/auth-laravel/config/bherila-auth.php).
 */
return [
    // People sign in at the identity provider, so the package's local credential routes
    // (password reset and change, passkeys, two-factor, password confirmation) stay off.
    'routes' => [
        'enabled' => false,
        'passkeys' => false,
        'password_resets' => false,
        'change_password' => false,
        'confirm_password' => false,
        'two_factor' => false,
    ],

    'oauth_client' => [
        // No defaults: the package's would point at a real provider. SignIn::available()
        // is false, and the sign-in routes 404, until both are set.
        'provider' => env('OAUTH_PROVIDER', ''),
        'base_url' => env('OAUTH_PROVIDER_URL', ''),
    ],

    'oauth_login' => [
        // Only an address the provider has proven signs in. Invitations are applied by
        // address, so an unproven one could claim someone else's invitation.
        'require_verified_email' => (bool) env('BHERILA_AUTH_OAUTH_REQUIRE_VERIFIED_EMAIL', true),
    ],

    // The agent OAuth server (auth-laravel's agent preset): this application issues the
    // tokens agents use for /api/v1 and /api/v1/mcp, with the scopes the operation
    // registry declares. Two protected resources, each its own audience (RFC 8707): a
    // REST token cannot open MCP, and an MCP token cannot call REST directly.
    'oauth_server' => AgentOAuthServer::config(Scopes::descriptions(), [
        'enabled' => (bool) env('OAUTH_SERVER_ENABLED', true),
        'resources' => [
            'rest' => ['path' => '/api/v1', 'scopes' => Scopes::rest()],
            'mcp' => ['path' => '/api/v1/mcp', 'scopes' => Scopes::mcp()],
        ],
        'assume_omitted_resource' => 'rest',
        'resource_required_scopes' => [Scopes::MCP_USE],
        'cors' => [
            'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('OAUTH_SERVER_CORS_ORIGINS', ''))))),
        ],
        'dynamic_clients' => [
            'enabled' => true,
            'required_columns' => ['dynamically_registered_at', 'last_used_at', 'scopes'],
            'registered_at_column' => 'dynamically_registered_at',
            'last_used_at_column' => 'last_used_at',
            'scopes_column' => 'scopes',
            'enforce_registered_scopes' => true,
            'retention_days' => (int) env('OAUTH_DYNAMIC_CLIENT_RETENTION_DAYS', 30),
        ],
    ]),
];
