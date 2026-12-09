<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Example feature test demonstrating safe database usage.
 *
 * This test uses RefreshDatabase, which will run migrations on each test.
 * Because we enforce SQLite in-memory via SafeTestCase, this is safe
 * and will never accidentally affect a MySQL database.
 */
class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that the application returns a successful response.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    public function test_signed_out_visitors_get_the_landing_page_with_a_sign_in_link(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('id="home"', false)
            ->assertSee('data-login-url="'.route('login').'"', false)
            ->assertDontSee('Welcome to Your New Project');
    }

    /**
     * Test that we are using SQLite in-memory database.
     *
     * This test verifies our safety mechanism is working.
     */
    public function test_database_is_sqlite_in_memory(): void
    {
        if ($this->getDatabaseDriver() === 'mariadb') {
            // CI's MariaDB lane: SafeTestCase only lets it through for a disposable `*_test` database.
            $this->assertStringEndsWith('_test', $this->getDatabaseName());

            return;
        }

        $this->assertEquals('sqlite', $this->getDatabaseDriver());
        $this->assertEquals(':memory:', $this->getDatabaseName());
    }

    /**
     * Test that database tables can be created via migrations.
     *
     * This confirms RefreshDatabase is working with SQLite.
     */
    public function test_migrations_create_expected_tables(): void
    {
        // These tables should exist after RefreshDatabase runs migrations
        $this->assertTrue(
            \Schema::hasTable('users'),
            'Users table should exist after migrations'
        );
        $this->assertTrue(
            \Schema::hasTable('sessions'),
            'Sessions table should exist after migrations'
        );
        $this->assertTrue(
            \Schema::hasTable('cache'),
            'Cache table should exist after migrations'
        );
        $this->assertTrue(
            \Schema::hasTable('jobs'),
            'Jobs table should exist after migrations'
        );
    }
}
