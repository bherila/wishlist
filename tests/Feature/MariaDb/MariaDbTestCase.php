<?php

namespace Tests\Feature\MariaDb;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Base for tests that only mean something on MariaDB (real row locks, real binary columns).
 * They are skipped on the default SQLite run and execute in CI's `Backend (MariaDB)` lane:
 * `./vendor/bin/phpunit -c phpunit.mariadb.xml --group mariadb`.
 *
 * These tests commit for real (child processes must see the rows), so each one starts on a
 * freshly migrated database instead of inside a rolled-back transaction. Rows are left behind;
 * the next test, or RefreshDatabase's own migrate:fresh, starts clean.
 */
#[Group('mariadb')]
abstract class MariaDbTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Needs MariaDB; run with phpunit.mariadb.xml.');
        }

        $this->freshDatabase();
    }

    protected function freshDatabase(): void
    {
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]), Artisan::output());
    }
}
