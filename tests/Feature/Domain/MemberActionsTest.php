<?php

namespace Tests\Feature\Domain;

use App\Domain\Lists\Actions\ApplyPendingInvitations;
use App\Domain\Lists\Actions\InviteMember;
use App\Domain\Lists\Actions\ListMembers;
use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\Actions\ResendInvitation;
use App\Domain\Lists\Actions\ShowList;
use App\Domain\Lists\Actions\SuggestInvitees;
use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\Events\MemberRemoved;
use App\Domain\Lists\InvitationLimits;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

final class MemberActionsTest extends DomainTestCase
{
    public function test_inviting_an_unknown_address_records_a_pending_member_and_fires_the_event(): void
    {
        Event::fake([InvitationRequested::class]);

        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => '  New.Person@Example.TEST ', 'note' => 'Join us']);

        $this->assertSame(['new.person@example.test', 'pending_signup', 'guest', null], [$member['email'], $member['status'], $member['role'], $member['user_id']]);
        Event::assertDispatched(InvitationRequested::class, fn (InvitationRequested $e) => ! $e->hasAccount() && $e->note === 'Join us' && ! $e->resend && $e->inviter->is($this->owner));
    }

    public function test_inviting_a_bound_account_binds_it_without_joining(): void
    {
        Event::fake([InvitationRequested::class]);
        $existing = User::factory()->create(['email' => 'known@example.test']);
        $existing->forceFill(['oauth_provider' => 'example-id', 'oauth_subject' => 'known'])->save();

        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'Known@example.test']);

        $this->assertSame([$existing->id, 'invited'], [$member['user_id'], $member['status']]);
        Event::assertDispatched(InvitationRequested::class, fn (InvitationRequested $e) => $e->hasAccount());
        app(ShowList::class)->handle($existing, $this->list);
        $this->assertSame('joined', ListMember::query()->where('user_id', $existing->id)->sole()->status());
    }

    public function test_only_owners_invite_and_duplicates_are_refused(): void
    {
        try {
            app(InviteMember::class)->handle($this->guest, $this->list, ['email' => 'x@example.test']);
            $this->fail('A guest invited someone.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ValidationException::class);
        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => $this->guest->email]);
    }

    public function test_invitations_are_rate_limited_per_inviter(): void
    {
        Event::fake([InvitationRequested::class]);
        for ($i = 0; $i < InvitationLimits::PER_INVITER_PER_DAY; $i++) {
            app(InviteMember::class)->handle($this->owner, $this->list, ['email' => "p{$i}@example.test"]);
        }

        $this->expectException(ThrottleRequestsException::class);
        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'one-more@example.test']);
    }

    public function test_resend_and_remove(): void
    {
        Event::fake([InvitationRequested::class, MemberRemoved::class]);
        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'later@example.test']);
        $pending = ListMember::query()->where('email', 'later@example.test')->sole();

        app(ResendInvitation::class)->handle($this->owner, $pending);
        Event::assertDispatched(InvitationRequested::class, fn (InvitationRequested $e) => $e->resend);

        $guestMember = ListMember::query()->where('user_id', $this->guest->id)->sole();
        app(RemoveMember::class)->handle($this->owner, $guestMember);
        Event::assertDispatched(MemberRemoved::class);
        $this->assertNotContains('Gwen Guest', array_column(app(ListMembers::class)->handle($this->owner, $this->list), 'name'));

        $this->expectException(ValidationException::class);
        app(RemoveMember::class)->handle($this->owner, ListMember::query()->where('user_id', $this->owner->id)->sole());
    }

    public function test_guests_see_members_without_addresses(): void
    {
        $members = app(ListMembers::class)->handle($this->guest, $this->list);

        $owner = collect($members)->firstWhere('user_id', $this->owner->id);
        $self = collect($members)->firstWhere('user_id', $this->guest->id);
        $this->assertIsArray($owner);
        $this->assertArrayHasKey('email', $owner);
        $this->assertNull($owner['email']);
        $this->assertSame($this->guest->email, $self['email'] ?? null);
    }

    public function test_suggestions_are_people_sharing_a_list_with_the_inviter(): void
    {
        $other = WishList::factory()->ownedBy($this->owner)->create();
        $aunt = User::factory()->create(['name' => 'Aunt May', 'email' => 'may@example.test']);
        ListMember::factory()->forUser($aunt)->create(['list_id' => $other->id]);
        ListMember::factory()->forUser($this->guest)->create(['list_id' => $other->id]);
        $unrelated = User::factory()->create(['name' => 'Aunt Unrelated']);

        $all = app(SuggestInvitees::class)->handle($this->owner, $this->list);
        $this->assertSame([$aunt->id], array_column($all, 'user_id'), 'Members of this list and strangers are excluded.');
        $this->assertSame(1, $all[0]['shared_list_count']);
        $this->assertSame([$other->title], $all[0]['shared_list_titles']);
        $this->assertSame([$aunt->id], array_column(app(SuggestInvitees::class)->handle($this->owner, $this->list, ['query' => 'may']), 'user_id'));
        $this->assertSame([], app(SuggestInvitees::class)->handle($this->owner, $this->list, ['query' => 'zzz']));
        $this->assertNotContains($unrelated->id, array_column($all, 'user_id'));

        $this->expectException(AuthorizationException::class);
        app(SuggestInvitees::class)->handle($this->guest, $this->list);
    }

    public function test_pending_invitations_bind_on_sign_in_by_normalised_address(): void
    {
        Event::fake([InvitationRequested::class]);
        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'Newcomer@Example.test']);
        $newcomer = User::factory()->create(['email' => 'newcomer@example.test']);

        $this->assertSame(1, app(ApplyPendingInvitations::class)->handle($newcomer, ' NEWCOMER@example.test'));
        $this->assertSame('guest', app(ShowList::class)->handle($newcomer, $this->list)['role']);
        $this->assertSame(0, app(ApplyPendingInvitations::class)->handle($newcomer, 'newcomer@example.test'));
    }

    public function test_a_pending_owner_invitation_does_not_count_as_another_owner(): void
    {
        Event::fake([MemberRemoved::class]);
        $pendingOwner = ListMember::factory()->owner()->create(['list_id' => $this->list->id, 'email' => 'co-owner@example.test']);
        $self = ListMember::query()->where('user_id', $this->owner->id)->sole();

        try {
            app(RemoveMember::class)->handle($this->owner, $self);
            $this->fail('The last bound owner was removed while only a pending owner invite remained.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('member', $e->errors());
        }
        $this->assertNull($self->fresh()?->removed_at);

        // Withdrawing the pending owner invite leaves the bound owner, so it is allowed.
        app(RemoveMember::class)->handle($this->owner, $pendingOwner);
        $this->assertNotNull($pendingOwner->fresh()?->removed_at);

        // With a second bound owner, either may step down.
        $coOwner = User::factory()->create();
        ListMember::factory()->forUser($coOwner)->owner()->create(['list_id' => $this->list->id]);
        app(RemoveMember::class)->handle($this->owner, $self->fresh() ?? $self);
        $this->assertNotNull($self->fresh()?->removed_at);
    }

    public function test_suggestion_search_treats_underscore_percent_and_bang_literally(): void
    {
        $other = WishList::factory()->ownedBy($this->owner)->create();
        $people = [];
        foreach (['a_b%c!d@example.test', 'axbyc!d@example.test', 'aybzzzc!d@example.test', 'a_b%cxd@example.test'] as $i => $email) {
            $people[$email] = User::factory()->create(['name' => "Person {$i}", 'email' => $email]);
            ListMember::factory()->forUser($people[$email])->create(['list_id' => $other->id]);
        }
        $ids = fn (string $query): array => array_column(app(SuggestInvitees::class)->handle($this->owner, $this->list, ['query' => $query]), 'user_id');

        $this->assertEqualsCanonicalizing([$people['a_b%c!d@example.test']->id, $people['a_b%cxd@example.test']->id], $ids('a_b'), '`_` must not match any character.');
        $this->assertEqualsCanonicalizing([$people['a_b%c!d@example.test']->id, $people['a_b%cxd@example.test']->id], $ids('a_b%c'), '`%` must not match any run.');
        $this->assertSame([$people['a_b%c!d@example.test']->id], $ids('a_b%c!d'), '`!` must match itself.');
        $this->assertSame([], $ids('a%c'));
    }
}
