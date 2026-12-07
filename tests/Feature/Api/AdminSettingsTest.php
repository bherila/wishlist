<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Support\DeploymentSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** /admin/settings and admin.settings.get: the deployment's settings for an administrator, never its secrets. */
final class AdminSettingsTest extends TestCase
{
    use RefreshDatabase;

    /** Every value here is a secret or carries one, whatever its name says. */
    private const array SECRETS = [
        'APP_KEY' => 'base64:c2VjcmV0LWFwcC1rZXktZm9yLXRlc3RzLW9ubHk=',
        'DB_PASSWORD' => 'hunter2-db',
        'ANTHROPIC_API_KEY' => 'sk-ant-api03-SECRETVALUE',
        'OAUTH_CLIENT_SECRET' => 'oauth-client-secret-value',
        'PASSPORT_PRIVATE_KEY' => '-----BEGIN PRIVATE KEY-----',
        'REDIS_URL' => 'redis://user:redis-pass@127.0.0.1:6379',
        'STATUS_URL' => 'https://status.example.test/ping?token=abc',
        'LOG_SLACK_WEBHOOK_URL' => 'https://hooks.example.test/services/T00/B00/xyz',
        'BACKUP_NAME' => 'Zq8vN3kLp0RtY7wXc2Bm',
        'MAIL_USERNAME' => 'smtp-user-name',
    ];

    private const array SHOWN = [
        'APP_ENV' => 'production',
        'APP_URL' => 'https://wishlists.example.test',
        'MAIL_MAILER' => 'brevo',
        'DUPLICATE_CHECK_PROVIDER' => 'anthropic',
        'MCP_CODE_NODE_BINARY' => '/usr/bin/node',
    ];

    private User $admin;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'agent_api.provider_administration_enabled' => true,
            'bherila-auth.oauth_client.provider' => 'example-id',
            'bherila-auth.oauth_client.base_url' => 'https://identity.example.test',
            'bherila-auth.oauth_client.client_id' => 'example-client',
            'bherila-auth.oauth_client.client_secret' => 'synthetic-secret',
        ]);
        $this->admin = User::factory()->create();
        $this->admin->forceFill(['oauth_provider' => 'example-id', 'oauth_subject' => 'admin-subject'])->save();
        Http::preventStrayRequests();
        Http::fake(['https://identity.example.test/api/reconciliation/identity-status' => fn (ClientRequest $request) => Http::response([
            'contract_version' => 1, 'active' => true, 'subject' => $request['subject'],
            'credential_version' => 0, 'recovery_epoch' => 1, 'provider_administrator' => $request['subject'] === 'admin-subject',
        ])]);

        $this->directory = sys_get_temp_dir().'/wishlist-settings-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $lines = [];
        foreach ([...self::SECRETS, ...self::SHOWN] as $key => $value) {
            $lines[] = $key.'="'.$value.'"';
        }
        // Under test the application reads .env.testing; write whichever file it reads.
        file_put_contents($this->directory.'/'.$this->app->environmentFile(), implode("\n", $lines)."\nEMPTY_ENABLED=\n");
        $this->app->useEnvironmentPath($this->directory);
    }

    protected function tearDown(): void
    {
        @unlink($this->directory.'/'.$this->app->environmentFile());
        @rmdir($this->directory);
        parent::tearDown();
    }

    public function test_an_administrator_sees_settings_but_never_a_secret(): void
    {
        Passport::actingAs($this->admin, ['lists:read']);

        $response = $this->withToken('test-token')->getJson('/api/v1/admin/settings')->assertOk();

        $body = (string) $response->getContent();
        foreach (self::SECRETS as $key => $secret) {
            $this->assertStringNotContainsString($secret, $body, $key);
        }
        $settings = array_column((array) $response->json('data.settings'), null, 'key');
        foreach (self::SECRETS as $key => $secret) {
            $this->assertSame([true, true, null], [$settings[$key]['set'], $settings[$key]['hidden'], $settings[$key]['value']], $key);
        }
        foreach (self::SHOWN as $key => $value) {
            $this->assertSame($value, $settings[$key]['value'], $key);
        }
        $this->assertSame([false, false, null], [$settings['EMPTY_ENABLED']['set'], $settings['EMPTY_ENABLED']['hidden'], $settings['EMPTY_ENABLED']['value']]);
        $this->assertSame([false, false], [$settings['ANTHROPIC_MODEL']['set'], $settings['ANTHROPIC_MODEL']['in_file']], 'Settings a feature needs are listed even when missing.');
        $this->assertContains('Duplicate check', array_column((array) $response->json('data.features'), 'name'));
    }

    public function test_only_an_administrator_gets_the_page_the_link_or_the_operation(): void
    {
        $this->actingAs($this->admin)->get('/admin/settings')->assertOk()->assertSee('admin-settings', false);
        $this->get('/settings/notifications')->assertSee('data-admin-settings-url="'.route('admin.settings').'"', false);

        $someone = User::factory()->create();
        $someone->forceFill(['oauth_provider' => 'example-id', 'oauth_subject' => 'someone'])->save();
        $this->actingAs($someone)->get('/admin/settings')->assertNotFound();
        $this->get('/settings/notifications')->assertSee('data-admin-settings-url=""', false);

        Passport::actingAs($someone, ['lists:read']);
        $this->withToken('test-token')->getJson('/api/v1/admin/settings')->assertForbidden();
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function values(): iterable
    {
        yield 'a setting' => ['MAIL_MAILER', 'smtp', true];
        yield 'a plain URL' => ['APP_URL', 'https://wishlists.example.test', true];
        yield 'a path' => ['DEPLOY_ENV_PATH', '/home/app/.config/app/deployment.env', true];
        yield 'a name that is not a setting' => ['SOMETHING', 'harmless', false];
        yield 'a secret-sounding name' => ['WEBHOOK_SIGNING_SECRET_NAME', 'x', false];
        yield 'max tokens is a setting, not a token' => ['ANTHROPIC_MAX_TOKENS', '8192', true];
        yield 'an access token' => ['GITHUB_TOKEN', 'abc', false];
        yield 'a URL with a user' => ['DATABASE_URL', 'mysql://u:p@db/app', false];
        yield 'a URL with a query' => ['STATUS_URL', 'https://example.test/?k=1', false];
        yield 'a random-looking value' => ['APP_NAME', 'aB3dE5gH7jK9mN1pQ3sT', false];
        yield 'base64' => ['SESSION_DRIVER', 'base64:abc', false];
    }

    #[DataProvider('values')]
    public function test_a_value_is_shown_only_when_its_name_and_value_are_harmless(string $key, string $value, bool $shown): void
    {
        $this->assertSame($shown, DeploymentSettings::showable($key, $value));
    }
}
