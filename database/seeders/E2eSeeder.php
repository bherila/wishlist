<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Test-only: the accounts the Playwright suite signs in as (E2eLoginController). They carry
 * an identity-provider subject, as real accounts do, so an invitation binds to them at once.
 * Never run against a real database; the suite points it at a throwaway SQLite file.
 */
class E2eSeeder extends Seeder
{
    public const OWNER_EMAIL = 'olive.owner@example.test';

    public const GUEST_EMAIL = 'gus.guest@example.test';

    public function run(): void
    {
        foreach ([
            ['Olive Owner', self::OWNER_EMAIL],
            ['Gus Guest', self::GUEST_EMAIL],
        ] as [$name, $email]) {
            $user = User::factory()->create(['name' => $name, 'email' => $email]);
            $user->forceFill(['oauth_provider' => 'e2e', 'oauth_subject' => 'e2e-'.$user->id])->save();
        }
    }
}
