<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\InvitationLimits;
use App\Domain\Lists\Invitations\ListLinks;
use App\Domain\Lists\MemberRole;
use App\Models\ListLink;
use App\Models\ListMember;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\Testing\FakeApplicationInviteLinks;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/** Links an owner shares themselves, each for one guest. */
final class ListLinksTest extends WiringTestCase
{
    private FakeApplicationInviteLinks $provider;

    /** @var array<string, list<int>> the links each subject used at the provider */
    private array $used = [];

    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'bherila-auth.oauth_client.provider' => 'example-id',
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'wishlist-client',
            'bherila-auth.oauth_client.client_secret' => 'wishlist-secret',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://id.example.test/*' => function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $subject = is_string($query['subject'] ?? null) ? $query['subject'] : '';
            $rows = array_map(fn (int $link): array => ['id' => $link, 'subject' => $subject, 'code_id' => $link,
                'redeemed_at' => '2026-12-28T10:00:00+00:00', 'payload' => ['list' => 'x']], $this->used[$subject] ?? []);

            return $this->down ? Http::response('', 503)
                : Http::response(['contract_version' => 1, 'application' => 'wishlist', 'redemptions' => $rows, 'next_after' => null]);
        }]);
        $this->provider = FakeApplicationInviteLinks::swap($this->app, remaining: 3);
    }

    private function link(?string $label = null, ?User $by = null): ListLink
    {
        $id = $this->actingAs($by ?? $this->owner)->postJson("/lists/{$this->list->id}/links", ['label' => $label])->assertCreated()->json('link.id');

        return ListLink::query()->whereKey($id)->sole();
    }

    private function asGuest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushSession();
    }

    /** Someone signed up through the link at the provider and now signs in here. */
    private function signedUpWith(ListLink $link, string $name): User
    {
        $this->provider->markUsed($link->provider_link_id);
        $person = $this->person($name, strtolower($name).'@example.test');
        $this->used[(string) $person->oauth_subject] = [$link->provider_link_id];

        return $person;
    }

    private function member(User $user): ?ListMember
    {
        return ListMember::query()->where('list_id', $this->list->id)->where('user_id', $user->id)->whereNull('removed_at')->first();
    }

    public function test_only_the_owner_who_made_a_link_sees_its_address(): void
    {
        $link = $this->link('Aunt Kath');
        $links = "/lists/{$this->list->id}/links";

        $this->getJson($links)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('links.0.url', route('join', ['code' => $link->code]))->assertJsonPath('links.0.label', 'Aunt Kath');
        self::assertStringNotContainsString((string) $link->code, json_encode(DB::table('list_links')->sole(), JSON_THROW_ON_ERROR));
        $this->actingAs($this->coOwner)->getJson($links)->assertOk()->assertJsonPath('links.0.url', null)->assertJsonPath('links.0.id', $link->id);

        foreach ([[$this->guest, 403], [$this->person('Stranger', 'stranger@example.test'), 404]] as [$person, $status]) {
            $this->actingAs($person)->getJson($links)->assertStatus($status);
            $this->postJson($links, [])->assertStatus($status);
            $this->deleteJson("{$links}/{$link->id}")->assertStatus($status);
        }
        $this->actingAs($this->owner)->postJson($links, ['label' => str_repeat('a', 81)])->assertJsonValidationErrors('label');
    }

    public function test_a_visitor_sees_who_invited_them_and_opening_the_link_uses_nothing(): void
    {
        $link = $this->link();
        $url = route('join', ['code' => $link->code]);

        $this->asGuest()->get($url)->assertOk()->assertSee('Olive Owner invited you to')->assertSee('Birthday list')
            ->assertSee((string) $link->provider_url)->assertDontSee('Dutch oven')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'none');
        self::assertSame('active', $link->refresh()->status);
        $this->get('/join/NOSUCH-LINK')->assertNotFound()->assertSee('This link has ended')->assertDontSee('Olive');
        $this->post($url)->assertRedirectContains('/login');
    }

    public function test_someone_with_an_account_joins_as_a_guest_and_nobody_else_can(): void
    {
        $link = $this->link();
        $url = "/join/{$link->code}";
        $kath = $this->person('Kath', 'kath@example.test');

        $this->actingAs($kath)->get($url)->assertOk()->assertSee('You will join as Kath');
        $this->post($url)->assertRedirect("/lists/{$this->list->id}");

        $member = $this->member($kath);
        self::assertSame([MemberRole::Guest, $this->owner->id, 'joined'], [$member?->role, $member?->invited_by_id, $member?->status()]);
        // Ended at the provider too, so it cannot also bring in a newcomer.
        self::assertSame('revoked', $this->provider->links((string) $this->owner->oauth_subject)[0]->status);
        self::assertSame(['used', null, $member->id], [$link->refresh()->status, $link->code, $link->member_id]);
        self::assertSame(1, DB::table('list_events')->where('type', 'member_joined')->where('member_id', $member->id)->count());

        $this->get($url)->assertRedirect("/lists/{$this->list->id}");
        $this->actingAs($mary = $this->person('Mary', 'mary@example.test'))->get($url)->assertNotFound();
        $this->post($url)->assertStatus(410)->assertSee('This link has ended');
        self::assertNull($this->member($mary));

        // Taken off the list: the link they used does not let them back.
        app(RemoveMember::class)->handle($this->owner, $member);
        $this->actingAs($kath)->post($url)->assertStatus(410);
        self::assertNull($this->member($kath));
    }

    public function test_owners_and_guests_opening_a_link_neither_use_it_nor_change_role(): void
    {
        $link = $this->link();
        foreach ([$this->owner, $this->coOwner, $this->guest] as $person) {
            $role = $this->member($person)?->role;
            $this->actingAs($person)->get("/join/{$link->code}")->assertRedirect("/lists/{$this->list->id}");
            $this->post("/join/{$link->code}")->assertRedirect("/lists/{$this->list->id}");
            self::assertSame($role, $this->member($person)?->role);
        }
        self::assertSame('active', $link->refresh()->status);
    }

    public function test_a_newcomer_is_on_the_list_when_they_first_sign_in(): void
    {
        $link = $this->link();
        $kath = $this->signedUpWith($link, 'Kath');
        $code = (string) $link->code;

        // Someone with an account is too late, and the owner sees the link was used.
        $this->actingAs($this->person('Mary', 'mary@example.test'))->post("/join/{$code}")->assertStatus(410);
        $this->actingAs($this->owner)->getJson("/lists/{$this->list->id}/links")->assertJsonPath('links.0.used', true)->assertJsonPath('links.0.url', null);

        $this->down = true;
        self::assertSame(0, app(ListLinks::class)->claimFor($kath), 'An outage never stops a sign-in.');
        $this->down = false;
        self::assertSame(1, app(ListLinks::class)->claimFor($kath));
        self::assertSame(0, app(ListLinks::class)->claimFor($kath));
        self::assertSame(MemberRole::Guest, $this->member($kath)?->role);
        $this->getJson("/lists/{$this->list->id}/links")->assertJsonPath('links', []);
    }

    public function test_someone_whose_sign_in_missed_their_link_gets_the_list_by_pressing_join(): void
    {
        $link = $this->link();
        $code = (string) $link->code;
        $kath = $this->signedUpWith($link, 'Kath');

        $this->actingAs($kath)->get("/join/{$code}")->assertOk();
        $this->post("/join/{$code}")->assertRedirect("/lists/{$this->list->id}");
        self::assertSame(MemberRole::Guest, $this->member($kath)?->role);
    }

    public function test_a_cancelled_link_and_one_from_a_former_owner_admit_nobody(): void
    {
        [$cancelled, $used, $orphan] = [$this->link(), $this->link(), $this->link(by: $this->coOwner)];
        $this->provider->markUsed($used->provider_link_id);
        $links = "/lists/{$this->list->id}/links";

        $code = (string) $cancelled->code;
        $this->actingAs($this->coOwner)->deleteJson("{$links}/{$cancelled->id}")->assertNoContent();
        $this->deleteJson("{$links}/{$used->id}")->assertStatus(409);
        self::assertSame(0, app(ListLinks::class)->claimFor($this->signedUpWith($cancelled, 'Late')));

        app(RemoveMember::class)->handle($this->owner, $this->member($this->coOwner) ?? new ListMember);
        $this->actingAs($this->person('Mary', 'mary@example.test'))->post("/join/{$orphan->code}")->assertStatus(410);
        self::assertSame(0, app(ListLinks::class)->claimFor($this->signedUpWith($orphan, 'Nell')));
        $this->asGuest()->get("/join/{$code}")->assertNotFound()->assertDontSee('Olive');
    }

    public function test_an_earlier_row_for_the_same_person_is_reused(): void
    {
        $pending = ListMember::factory()->create(['list_id' => $this->list->id, 'user_id' => null, 'email' => 'kath@example.test', 'role' => MemberRole::Owner, 'joined_at' => null]);
        $kath = $this->person('Kath', 'kath@example.test');
        $code = $this->link()->code;
        $this->actingAs($kath)->post("/join/{$code}")->assertRedirect("/lists/{$this->list->id}");
        self::assertSame([$pending->id, MemberRole::Owner], [$this->member($kath)?->id, $this->member($kath)?->role]);

        // Removed as an owner, then let back in by link: a guest.
        app(RemoveMember::class)->handle($this->owner, $pending->refresh());
        $code = $this->link()->code;
        $this->actingAs($kath)->post("/join/{$code}")->assertRedirect("/lists/{$this->list->id}");
        self::assertSame([$pending->id, MemberRole::Guest], [$this->member($kath)?->id, $this->member($kath)?->role]);
    }

    public function test_refusals_are_explained_and_the_daily_limit_is_shared_with_email(): void
    {
        $links = "/lists/{$this->list->id}/links";
        $this->provider->refuseNext(ApplicationInvitationError::InviteAllowanceSpent);
        $this->actingAs($this->owner)->postJson($links, [])->assertForbidden()
            ->assertJsonPath('message', 'You cannot invite new people right now. Someone who already uses '.config('app.name').' can still be added by email.');
        $this->provider->refuseNext(ApplicationInvitationError::Unavailable);
        $this->postJson($links, [])->assertStatus(503);

        foreach (range(1, InvitationLimits::PER_INVITER_PER_DAY) as $ignored) {
            RateLimiter::hit('invitations:inviter:'.$this->owner->id, 86400);
        }
        $this->postJson($links, [])->assertStatus(429);
        self::assertSame(0, ListLink::query()->count());
    }
}
