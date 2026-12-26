<?php

namespace Tests\Feature\Auth;

use App\Domain\Lists\ListViewer;
use App\Http\Middleware\FinishBrowserSignOut;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use BWH\Auth\OAuth\Impersonation\ImpersonationClaims;
use BWH\Auth\OAuth\Impersonation\ImpersonationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as BrowserRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Sign-in through the identity provider, against a faked provider. The account rules are the
 * package's (SubjectBoundAccounts); these tests pin the ones this template relies on.
 */
final class OAuthSignInTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER = 'example-id';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bherila-auth.oauth_client.provider' => self::PROVIDER,
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'template-client',
            'bherila-auth.oauth_client.client_secret' => 'template-secret',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
    }

    public function test_the_sign_in_routes_do_not_exist_without_a_provider_client(): void
    {
        config(['bherila-auth.oauth_client.client_id' => null]);

        $this->get('/login')->assertNotFound();
        $this->get('/oauth/redirect')->assertNotFound();
        $this->get('/oauth/callback?state=s&code=c')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_a_provider_without_a_stable_name_is_not_a_configured_client(): void
    {
        config(['bherila-auth.oauth_client.provider' => '']);

        $this->get('/oauth/redirect')->assertNotFound();
    }

    public function test_the_login_page_offers_the_provider_and_keeps_the_return_path(): void
    {
        $this->withoutVite();

        $this->get('/login?redirect=/lists/7')
            ->assertOk()
            ->assertSee(route('oauth.redirect', ['redirect' => '/lists/7']), false);
    }

    public function test_switching_accounts_keeps_the_return_path_local(): void
    {
        $this->withoutVite();
        $destination = '/lists/7?part=2';
        $switch = $this->endSessionUrl(['post_logout_redirect_uri' => route('oauth.redirect')]);

        $this->get('/login?'.http_build_query(['redirect' => $destination]))
            ->assertOk()
            ->assertSeeText('Use another account')
            ->assertSee('href="'.e($switch).'" rel="nofollow noreferrer"', false)
            ->assertSessionHas('url.intended', url($destination));

        $this->get('/oauth/redirect')->assertRedirect()->assertSessionHas('oauth.login.state');
        $this->fakeProvider('other-subject', 'Other Person', 'other@example.test');
        $this->returnFromProvider()->assertRedirect($destination);
    }

    public function test_switching_accounts_does_not_remember_an_external_destination(): void
    {
        $this->withoutVite();
        $this->get('/login?redirect=https://elsewhere.example.test/')
            ->assertOk()
            ->assertSeeText('Use another account')
            ->assertSessionMissing('url.intended');
    }

    public function test_sign_in_starts_an_authorization_code_flow_with_pkce(): void
    {
        $location = (string) $this->get('/oauth/redirect')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://id.example.test/oauth/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('code', $query['response_type'] ?? null);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertSame('template-client', $query['client_id'] ?? null);
        $this->assertSame(session('oauth.login.state'), $query['state'] ?? null);
    }

    public function test_first_sign_in_creates_an_account_bound_by_subject(): void
    {
        $this->fakeProvider('subject-1', 'New Person', 'new@example.test');

        $this->returnFromProvider()->assertRedirect('/');

        $user = User::query()->where('oauth_provider', self::PROVIDER)->where('oauth_subject', 'subject-1')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('new@example.test', $user->email);
    }

    public function test_first_sign_in_applies_pending_list_invitations_for_the_verified_address(): void
    {
        $list = WishList::factory()->create();
        $pending = ListMember::factory()->create(['list_id' => $list->id, 'email' => 'invited@example.test']);
        $other = ListMember::factory()->create(['email' => 'someone-else@example.test']);
        $this->fakeProvider('subject-7', 'Invited Person', 'Invited@Example.test');

        $this->returnFromProvider()->assertRedirect('/');

        $user = User::query()->where('oauth_subject', 'subject-7')->sole();
        $bound = $pending->fresh();
        $this->assertNotNull($bound);
        $this->assertSame($user->id, $bound->user_id);
        $this->assertNotNull($bound->joined_at);
        $this->assertNull($other->fresh()?->user_id);
        $this->assertTrue(ListViewer::for($user, $list)->isGuest());
    }

    public function test_an_absent_verification_claim_applies_no_invitation(): void
    {
        $pending = ListMember::factory()->create(['email' => 'unclaimed@example.test']);
        $this->fakeProvider('subject-8', 'Maybe Person', 'unclaimed@example.test', verified: null);

        $this->returnFromProvider();

        $this->assertNull($pending->fresh()?->user_id);
    }

    public function test_a_returning_person_is_found_by_subject_even_after_changing_address(): void
    {
        $user = User::factory()->create(['email' => 'old@example.test']);
        $user->forceFill(['oauth_provider' => self::PROVIDER, 'oauth_subject' => 'subject-2'])->save();
        $this->fakeProvider('subject-2', 'Same Person', 'renamed@example.test');

        $this->returnFromProvider()->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertSame('renamed@example.test', $user->fresh()?->email);
        $this->assertSame(1, User::query()->count());
    }

    public function test_an_address_never_adopts_an_unbound_account(): void
    {
        $existing = User::factory()->create(['email' => 'holder@example.test']);
        $this->fakeProvider('stranger-subject', 'Someone Else', 'holder@example.test');

        // Another account already holds the address: refused, with nothing linked or created.
        $this->returnFromProvider()->assertStatus(409);

        $this->assertGuest();
        $this->assertNull($existing->fresh()?->oauth_subject);
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_bound_account_whose_address_collides_with_another_is_refused(): void
    {
        $bound = User::factory()->create(['email' => 'mine@example.test']);
        $bound->forceFill(['oauth_provider' => self::PROVIDER, 'oauth_subject' => 'subject-3'])->save();
        $other = User::factory()->create(['email' => 'taken@example.test']);
        $this->fakeProvider('subject-3', 'Mover', 'taken@example.test');

        $this->returnFromProvider()->assertStatus(409);

        $this->assertGuest();
        $this->assertSame('mine@example.test', $bound->fresh()?->email);
        $this->assertSame('taken@example.test', $other->fresh()?->email);
    }

    public function test_a_disabled_account_cannot_sign_in(): void
    {
        $user = User::factory()->create(['email' => 'disabled@example.test']);
        $user->forceFill([
            'oauth_provider' => self::PROVIDER,
            'oauth_subject' => 'subject-4',
            'disabled_at' => now(),
        ])->save();
        $this->fakeProvider('subject-4', 'Disabled Person', 'disabled@example.test');

        $this->returnFromProvider()->assertForbidden();

        $this->assertGuest();
    }

    public function test_an_address_the_provider_has_not_proven_cannot_sign_in(): void
    {
        $this->fakeProvider('subject-5', 'Unproven', 'unproven@example.test', verified: null);

        $this->returnFromProvider()->assertForbidden();

        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
    }

    public function test_an_unproven_address_is_told_how_to_confirm_it_and_sign_in_again(): void
    {
        $this->fakeProvider('subject-9', 'Admin Created', 'new-family@example.test', verified: null);

        $this->returnFromProvider()
            ->assertForbidden()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Confirm your email address first')
            ->assertSee('new-family@example.test')
            ->assertSee('href="https://id.example.test/forgot-password"', false)
            ->assertSee('href="'.route('oauth.redirect').'"', false);

        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
    }

    public function test_browser_sign_out_starts_a_new_navigation_under_the_same_origin_form_policy(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['oauth_provider' => self::PROVIDER, 'oauth_subject' => 'subject-6'])->save();
        $this->actingAs($user)->withSession(['private' => true]);

        $this->assertBrowserSignOut($this->endSessionUrl(['post_logout_redirect_uri' => url('/')]));
    }

    // When disabled, the package middleware ends the view before the controller runs.
    #[TestWith([true, 600])]
    #[TestWith([false, 600])]
    #[TestWith([true, -60])]
    public function test_stopping_view_as_ends_only_the_impersonation(bool $enabled, int $remaining): void
    {
        config(['bherila-auth.impersonation.enabled' => $enabled]);
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['private' => true]);
        $request = BrowserRequest::create('/');
        $request->setLaravelSession(app('session.store'));
        ImpersonationContext::start($request, $user, 'subject-6', new ImpersonationClaims(
            'actor', 'Support', 'view123', time() + $remaining, 'Test',
        ));

        $this->assertBrowserSignOut($this->endSessionUrl(['impersonation' => 'view123']));
    }

    /** @param  array<string, string>  $query */
    private function endSessionUrl(array $query): string
    {
        return 'https://id.example.test/oauth/end-session?'.http_build_query(['client_id' => 'template-client', ...$query]);
    }

    private function assertBrowserSignOut(string $destination): void
    {
        $response = $this->post('/logout', [], ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'])
            ->assertOk()
            ->assertHeaderMissing('Location')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('<meta http-equiv="refresh" content="0;url='.e($destination).'"', false)
            ->assertSee('<a href="'.e($destination).'"', false)
            ->assertCookie((string) config('session.cookie'))
            ->assertSessionMissing('private')
            ->assertSessionMissing(ImpersonationContext::SESSION_KEY);

        $this->assertGuest();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertMatchesRegularExpression("/(?:^|; *)form-action 'self'(?:;|$)/", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_signing_out_ends_the_session_at_the_provider(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['oauth_provider' => self::PROVIDER, 'oauth_subject' => 'subject-6'])->save();

        $location = (string) $this->actingAs($user)->post('/logout', [], ['Accept' => '*/*'])->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://id.example.test/oauth/end-session?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('template-client', $query['client_id'] ?? null);
        $this->assertGuest();
    }

    public function test_a_browser_sign_out_keeps_the_response_cookies(): void
    {
        $request = BrowserRequest::create('/logout', 'POST', server: ['HTTP_ACCEPT' => 'text/html']);
        $request->setRouteResolver(fn () => app('router')->getRoutes()->getByName('logout'));
        $target = $this->endSessionUrl(['post_logout_redirect_uri' => url('/')]);
        $redirect = redirect()->away($target)->withCookie(cookie()->forget('remember'));

        $response = (new FinishBrowserSignOut)->handle($request, fn () => $redirect);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($redirect->headers->getCookies(), $response->headers->getCookies());
    }

    public function test_an_inertia_client_keeps_its_location_response(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/logout', [], ['Accept' => 'text/html', 'X-Inertia' => 'true'])
            ->assertConflict()
            ->assertHeader('X-Inertia-Location', $this->endSessionUrl(['post_logout_redirect_uri' => url('/')]));

        $this->assertGuest();
    }

    public function test_a_json_client_keeps_the_provider_redirect(): void
    {
        $this->actingAs(User::factory()->create())->postJson('/logout')
            ->assertRedirect($this->endSessionUrl(['post_logout_redirect_uri' => url('/')]));

        $this->assertGuest();
    }

    public function test_signing_out_without_a_provider_client_stays_local(): void
    {
        config(['bherila-auth.oauth_client.client_id' => null]);
        $user = User::factory()->create();

        $this->actingAs($user)->post('/logout', [], ['Accept' => 'text/html'])->assertRedirect('/');

        $this->assertGuest();
    }

    /**
     * @return TestResponse<Response>
     */
    private function returnFromProvider(): TestResponse
    {
        return $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => str_repeat('v', 64),
        ])->get('/oauth/callback?state=expected-state&code=authorization-code');
    }

    private function fakeProvider(string $subject, string $name, string $email, ?bool $verified = true): void
    {
        Http::fake(function (Request $request) use ($subject, $name, $email, $verified) {
            if ($request->url() === 'https://id.example.test/oauth/token') {
                $this->assertSame('authorization_code', $request['grant_type']);
                $this->assertSame(str_repeat('v', 64), $request['code_verifier']);

                return Http::response(['access_token' => 'test-access-token', 'token_type' => 'Bearer'], 200);
            }

            if ($request->url() === 'https://id.example.test/api/oauth/user') {
                $identity = ['sub' => $subject, 'name' => $name, 'email' => $email];
                if ($verified !== null) {
                    $identity['email_verified'] = $verified;
                }

                return Http::response($identity, 200);
            }

            return Http::response([], 404);
        });
    }
}
