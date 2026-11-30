<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\InviteMember;
use App\Domain\Lists\Invitations\ProviderInvitationStatus;
use App\Domain\Lists\ListViewer;
use App\Models\ListMember;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationClient;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Inviting an address with no account, against the real provider client and a provider faked at
 * the HTTP layer: the provider is asked with this application's client credentials and a signed
 * actor assertion naming the inviter; the link is kept for the inviter alone; and the invitee's
 * first sign-in with that verified address joins them to the list.
 */
final class PendingInvitationFlowTest extends WiringTestCase
{
    private const ISSUER = 'https://id.example.test';

    private const LINK = self::ISSUER.'/invitations/accept-token-example';

    /** @var list<Request> */
    private array $invitationRequests = [];

    private int $invitationStatus = 201;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        config([
            'bherila-auth.oauth_client.provider' => 'example-id',
            'bherila-auth.oauth_client.base_url' => self::ISSUER,
            'bherila-auth.oauth_client.client_id' => 'wishlist-client',
            'bherila-auth.oauth_client.client_secret' => 'wishlist-secret',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
            'bherila-auth.application_invitations.key_id' => 'wishlist-test',
            'bherila-auth.application_invitations.private_key' => $pem,
            'bherila-auth.application_invitations.token_cache_store' => 'array',
        ]);
        $this->assertInstanceOf(ApplicationInvitationClient::class, app(ApplicationInvitations::class));
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if ($request->url() === self::ISSUER.'/oauth/token' && $request['grant_type'] === 'client_credentials') {
                return Http::response(['token_type' => 'Bearer', 'expires_in' => 300, 'access_token' => 'invitation-client-token']);
            }
            if ($request->url() === self::ISSUER.'/api/application-invitations') {
                $this->invitationRequests[] = $request;

                return $this->invitationStatus === 201
                    ? Http::response(['invitation' => ['id' => 42, 'status' => 'pending', 'expires_at' => '2026-12-07T12:00:00Z', 'link' => self::LINK, 'email_sent' => true]], 201)
                    : Http::response(['error' => 'unavailable'], $this->invitationStatus);
            }
            if ($request->url() === self::ISSUER.'/oauth/token' && $request['grant_type'] === 'authorization_code') {
                return Http::response(['access_token' => 'sign-in-token', 'token_type' => 'Bearer']);
            }
            if ($request->url() === self::ISSUER.'/api/oauth/user') {
                return Http::response(['sub' => 'newcomer01', 'name' => 'Nia Newcomer', 'email' => 'Nia@Example.test', 'email_verified' => true]);
            }

            return Http::response([], 404);
        });
    }

    public function test_the_provider_invites_the_address_and_the_first_sign_in_joins_the_list(): void
    {
        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'nia@example.test']);

        $this->assertCount(1, $this->invitationRequests);
        $request = $this->invitationRequests[0];
        $this->assertSame('Bearer invitation-client-token', $request->header('Authorization')[0] ?? null);
        $this->assertSame(['email' => 'nia@example.test'], $request->data());
        $assertion = (string) ($request->header('Actor-Assertion')[0] ?? '');
        $claims = json_decode((string) base64_decode(strtr(explode('.', $assertion)[1] ?? '', '-_', '+/')), true);
        $this->assertIsArray($claims);
        $this->assertSame('sub'.$this->owner->id, $claims['sub'] ?? null, 'The provider is told who is inviting.');
        Mail::assertNothingQueued();

        $row = ListMember::query()->findOrFail((int) $member['id']);
        $this->assertSame(42, $row->provider_invitation_id);
        $this->assertSame(ProviderInvitationStatus::Sent, $row->provider_invitation_status);
        $this->actingAs($this->owner)->getJson('/lists/'.$this->list->id.'/members/'.$row->id.'/invitation')->assertJson(['link' => self::LINK]);
        $this->actingAs($this->coOwner)->getJson('/lists/'.$this->list->id.'/members/'.$row->id.'/invitation')->assertJson(['link' => null]);
        auth()->logout();

        // The invitee accepts at the provider, then signs in here for the first time.
        $this->withSession(['oauth.login.state' => 'expected-state', 'oauth.login.code_verifier' => str_repeat('v', 64)])
            ->get('/oauth/callback?state=expected-state&code=authorization-code')
            ->assertRedirect();

        $nia = User::query()->where('oauth_subject', 'newcomer01')->sole();
        $row->refresh();
        $this->assertSame($nia->id, $row->user_id);
        $this->assertNotNull($row->joined_at);
        $this->assertNull($row->provider_invitation_link, 'The spent link is not kept.');
        $this->assertTrue(ListViewer::for($nia, $this->list)->isGuest());
    }

    public function test_a_provider_outage_leaves_the_member_retrying(): void
    {
        $this->invitationStatus = 503;

        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'nia@example.test']);

        $row = ListMember::query()->findOrFail((int) $member['id']);
        $this->assertSame(ProviderInvitationStatus::Retrying, $row->provider_invitation_status);
        $this->assertNull($row->provider_invitation_link);
        $this->assertSame('pending_signup', $row->status());
    }
}
