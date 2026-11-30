<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use BWH\Auth\Testing\AssertsAgentOAuthContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An unauthenticated agent request is challenged with its own resource's RFC 9728 metadata.
 * The MCP route once answered a bare 401: Laravel sorts `auth:api` ahead of
 * ExpectOAuthResource, so the exception rendered before the route named its resource.
 */
final class McpChallengeTest extends TestCase
{
    use AssertsAgentOAuthContract;
    use RefreshDatabase;

    #[Test]
    public function the_mcp_endpoint_challenges_with_its_own_resource_metadata(): void
    {
        $this->assertProtectedResourceChallenge('POST', '/api/v1/mcp', (string) config('bherila-auth.oauth_server.resources.mcp.uri'));
    }

    #[Test]
    public function the_rest_api_challenges_with_its_own_resource_metadata(): void
    {
        $this->assertProtectedResourceChallenge('GET', '/api/v1/context', (string) config('bherila-auth.oauth_server.resources.rest.uri'));
    }
}
