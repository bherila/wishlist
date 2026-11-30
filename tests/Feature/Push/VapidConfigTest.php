<?php

namespace Tests\Feature\Push;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class VapidConfigTest extends TestCase
{
    public function test_config_declares_the_three_vapid_keys(): void
    {
        foreach (['subject', 'public_key', 'private_key'] as $key) {
            $this->assertArrayHasKey($key, config('webpush.vapid'));
        }
    }

    public function test_env_example_documents_the_env_keys(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));
        foreach (['VAPID_SUBJECT', 'VAPID_PUBLIC_KEY', 'VAPID_PRIVATE_KEY'] as $key) {
            $this->assertMatchesRegularExpression('/^'.$key.'=/m', $example);
        }
    }

    public function test_command_generates_a_usable_key_pair(): void
    {
        $this->assertSame(0, Artisan::call('webpush:vapid'));
        $out = Artisan::output();

        $this->assertMatchesRegularExpression('/^VAPID_PUBLIC_KEY=[A-Za-z0-9_-]{87}$/m', $out);
        $this->assertMatchesRegularExpression('/^VAPID_PRIVATE_KEY=[A-Za-z0-9_-]{43}$/m', $out);
    }

    public function test_layout_exposes_the_public_key_and_manifest(): void
    {
        config(['webpush.vapid.public_key' => 'PUBKEY']);
        $this->get('/')->assertOk()
            ->assertSee('<meta name="vapid-public-key" content="PUBKEY">', false)
            ->assertSee('rel="manifest"', false)
            ->assertSee('apple-touch-icon', false);
    }
}
