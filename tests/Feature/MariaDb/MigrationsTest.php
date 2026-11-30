<?php

namespace Tests\Feature\MariaDb;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;

#[Group('mariadb')]
final class MigrationsTest extends MariaDbTestCase
{
    public function test_every_migration_runs_on_a_blank_database_and_rolls_back_to_nothing_but_the_ledger(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true, '--step' => 1000]), Artisan::output());
        $this->assertSame(['migrations'], array_map(
            fn (object $t): string => (string) array_values((array) $t)[0],
            DB::select('SHOW TABLES'),
        ));

        $this->freshDatabase();
        $this->assertTrue(Schema::hasTable('claims'));
    }

    public function test_oauth_identity_columns_are_exact_byte_strings_with_a_composite_unique_index(): void
    {
        foreach (['oauth_provider', 'oauth_subject'] as $column) {
            $type = DB::selectOne(
                'SELECT DATA_TYPE AS t, IS_NULLABLE AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['users', $column],
            );
            $this->assertSame('varbinary', strtolower((string) $type->t), "users.{$column} must be VARBINARY");
            $this->assertSame('YES', $type->n, "users.{$column} must stay nullable");
        }

        $index = DB::select(
            'SELECT COLUMN_NAME AS c, NON_UNIQUE AS nu FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX',
            ['users', 'users_oauth_identity_unique'],
        );
        $this->assertSame(['oauth_provider', 'oauth_subject'], array_column(array_map(fn (object $r): array => (array) $r, $index), 'c'));
        $this->assertSame('0', (string) $index[0]->nu, 'the identity index must be unique');
    }

    public function test_subjects_compare_exactly_and_a_duplicate_binding_is_refused(): void
    {
        $bind = fn (string $subject): User => User::factory()->create([
            'oauth_provider' => 'idp',
            'oauth_subject' => $subject,
        ]);

        // Case and trailing space are part of the identity, so none of these collide.
        $bind('Alice');
        $bind('alice');
        $bind('alice ');
        $this->assertSame(3, User::query()->where('oauth_provider', 'idp')->count());
        $this->assertSame(1, User::query()->where('oauth_subject', 'Alice')->count());

        try {
            $bind('Alice');
            $this->fail('A second account bound to the same subject must be refused.');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->errorInfo[0] ?? null);
        }
    }
}
