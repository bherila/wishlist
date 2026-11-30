<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OauthMigrationConnectionTest extends TestCase
{
    public function test_oauth_metadata_migrations_follow_passport_connection(): void
    {
        config([
            'database.connections.oauth_alt' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'passport.connection' => 'oauth_alt',
        ]);

        $alt = Schema::connection('oauth_alt');
        foreach (['oauth_clients', 'oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens'] as $table) {
            $alt->create($table, function ($t): void {
                $t->string('id')->primary();
            });
        }

        foreach (['2026_11_30_201960_add_oauth_server_metadata', '2026_11_30_201961_add_provider_identity_to_oauth_credentials'] as $file) {
            $migration = require database_path("migrations/{$file}.php");
            $migration->up();
        }

        $this->assertTrue($alt->hasColumn('oauth_clients', 'scopes'));
        $this->assertTrue($alt->hasColumn('oauth_access_tokens', 'resource_uri'));
        $this->assertTrue($alt->hasColumn('oauth_refresh_tokens', 'provider_user_id'));
    }
}
