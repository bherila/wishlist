<?php

namespace Tests\Feature\E2e;

use App\Models\User;
use App\Support\E2eLogin;
use BWH\Auth\OAuth\AuthenticationRequirement;
use BWH\Auth\OAuth\Session\AuthenticationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\OwnerSurfaces\OwnerSurfaceRegistry;
use Tests\TestCase;

/** The Playwright sign-in route must not exist unless both switches are on. */
class E2eLoginRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_route_is_not_registered_and_answers_404_by_default(): void
    {
        $this->assertFalse(Route::has('e2e.login'));
        $this->get('/__e2e/login/anyone@example.test')->assertNotFound();
        $this->assertGuest();
    }

    /** @return array<string, array{string, mixed, bool}> */
    public static function switches(): array
    {
        return [
            'testing and flag' => ['testing', 'true', true],
            'testing and boolean flag' => ['testing', true, true],
            'testing without the flag' => ['testing', null, false],
            'testing with the flag off' => ['testing', 'false', false],
            'testing with an empty flag' => ['testing', '', false],
            'local with the flag' => ['local', 'true', false],
            'production with the flag' => ['production', 'true', false],
            'staging with the flag' => ['staging', true, false],
        ];
    }

    #[DataProvider('switches')]
    public function test_both_switches_are_required(string $environment, mixed $flag, bool $expected): void
    {
        $this->assertSame($expected, E2eLogin::allows($environment, $flag));
    }

    public function test_the_flag_is_off_in_the_shipped_configuration(): void
    {
        $this->assertFalse(config('e2e.login_enabled'));
        $this->assertFalse(E2eLogin::enabled());
    }

    public function test_the_owner_surface_census_stays_green_with_the_route_registered(): void
    {
        $this->enableRoute();
        $this->assertTrue(Route::has('e2e.login'));

        $discovered = OwnerSurfaceRegistry::discovered();
        $registered = array_keys(OwnerSurfaceRegistry::registered());

        $this->assertContains('route:e2e.login', $discovered);
        $this->assertSame([], array_values(array_diff($discovered, $registered)));
        $this->assertSame([], array_values(array_diff($registered, $discovered)));
    }

    public function test_the_route_signs_in_a_known_account_when_enabled(): void
    {
        $this->enableRoute();
        $user = User::factory()->create(['email' => 'e2e@example.test']);

        $this->get('/__e2e/login/e2e@example.test')->assertRedirect('/')
            ->assertSessionHas(AuthenticationContext::SESSION_KEY.'.acr', AuthenticationRequirement::ACR_SINGLE)
            ->assertSessionHas(AuthenticationContext::SESSION_KEY.'.amr', ['pwd']);
        $this->assertAuthenticatedAs($user);
        $this->get('/__e2e/login/nobody@example.test')->assertNotFound();
    }

    /** Rebuilds the application with both switches on: routes register at boot. */
    private function enableRoute(): void
    {
        $this->tearDownTheTestEnvironment();
        $_SERVER['E2E_LOGIN_ENABLED'] = $_ENV['E2E_LOGIN_ENABLED'] = 'true';
        $this->setUpTheTestEnvironment();
        $this->withoutVite();
        $this->beforeApplicationDestroyed(function (): void {
            unset($_SERVER['E2E_LOGIN_ENABLED'], $_ENV['E2E_LOGIN_ENABLED']);
        });
    }
}
