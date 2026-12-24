<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\InviteMember;
use App\Domain\Lists\Actions\ListMembers;
use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\Actions\ResendInvitation;
use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\Events\MemberRemoved;
use App\Domain\Lists\Invitations\ProviderInvitationStatus;
use App\Listeners\Lists\RevokeProviderInvitation;
use App\Listeners\Lists\SendInvitation;
use App\Mail\InvitationMail;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\WishList;
use BWH\Auth\OAuth\Invitations\AddressInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\InvitationStatus;
use BWH\Auth\OAuth\Invitations\InviteAuthority;
use BWH\Auth\OAuth\Invitations\IssuedInvitation;
use BWH\Auth\OAuth\Invitations\RevokedInvitation;
use BWH\Auth\Testing\FakeApplicationInvitations;
use Closure;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use SensitiveParameter;
use Tests\Support\RecordingPushTransport;

/** InvitationRequested → an email (account here) or a provider invitation (no account yet). */
final class InvitationDeliveryTest extends WiringTestCase
{
    private FakeApplicationInvitations $provider;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->provider = FakeApplicationInvitations::swap($this->app);
        // Another worker holding an address shows at once, not after the production wait.
        $this->app->bind(AddressInvitations::class, fn (): AddressInvitations => new AddressInvitations(app(ApplicationInvitations::class), waitSeconds: 0));
        Event::listen(MessageLogged::class, function (MessageLogged $log): void {
            $this->logged[] = $log->message.' '.json_encode($log->context);
        });
    }

    public function test_someone_with_an_account_gets_the_invitation_email_and_push(): void
    {
        $newcomer = $this->person('Nell New', 'nell@example.test');
        $push = RecordingPushTransport::install($this->app, $newcomer);

        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'Nell@Example.test', 'note' => 'Hope you can come']);

        Mail::assertQueued(InvitationMail::class, fn (InvitationMail $m): bool => $m->hasTo('nell@example.test')
            && ! $m->data->inviteeIsOwner && $m->data->note === 'Hope you can come' && $m->data->inviterName === 'Olive Owner'
            && $m->data->listUrl === route('lists.show', $this->list->id) && $m->data->occasionLabel === 'Birthday');
        $this->assertSame('Olive Owner invited you to Birthday list', $push->to($newcomer)[0]['title']);
        $this->provider->assertNothingRequested();
    }

    public function test_a_co_owner_gets_the_owner_copy(): void
    {
        $this->person('Cora Coowner', 'cora@example.test');

        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'cora@example.test', 'role' => 'owner']);

        Mail::assertQueued(InvitationMail::class, fn (InvitationMail $m): bool => $m->data->inviteeIsOwner);
    }

    public function test_the_invitation_email_respects_the_preference(): void
    {
        $quiet = $this->person('Quinn Quiet', 'quinn@example.test');
        NotificationPreference::forUser($quiet)->forceFill(['invitations_email' => false])->save();

        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'quinn@example.test']);

        Mail::assertNothingQueued();
    }

    public function test_someone_without_an_account_is_invited_by_the_provider_and_only_the_inviter_sees_the_link(): void
    {
        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);

        $this->provider->assertCreated('pending@example.test', actor: 'sub'.$this->owner->id);
        Mail::assertNothingQueued();
        $row = ListMember::query()->findOrFail((int) $member['id']);
        $this->assertSame(ProviderInvitationStatus::Sent, $row->provider_invitation_status);
        $this->assertSame(1, $row->provider_invitation_id);
        $link = (string) $row->provider_invitation_link;
        $this->assertStringStartsWith(FakeApplicationInvitations::LINK_BASE, $link);

        // Encrypted at rest, hidden from serialization, never logged.
        $stored = (string) DB::table('list_members')->where('id', $row->id)->value('provider_invitation_link');
        $this->assertStringNotContainsString($link, $stored);
        $this->assertArrayNotHasKey('provider_invitation_link', $row->toArray());
        $this->assertStringNotContainsString($link, json_encode($member, JSON_UNESCAPED_SLASHES) ?: '');
        $this->assertStringNotContainsString($link, implode("\n", $this->logged));

        $url = '/lists/'.$this->list->id.'/members/'.$row->id.'/invitation';
        $this->actingAs($this->owner)->getJson($url)->assertOk()
            ->assertJson(['status' => 'pending_signup', 'delivery' => 'sent', 'retryable' => false, 'link' => $link])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($this->coOwner)->getJson($url)->assertOk()->assertJson(['delivery' => 'sent', 'link' => null]);
        $this->actingAs($this->guest)->getJson($url)->assertForbidden();
        $this->actingAs($this->person('Stranger', 'stranger@example.test'))->getJson($url)->assertNotFound();
    }

    public function test_an_unavailable_provider_leaves_a_retryable_state_and_a_resend_tries_again(): void
    {
        $this->provider->refuseNext('create', ApplicationInvitationError::Unavailable);

        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);

        $row = ListMember::query()->findOrFail((int) $member['id']);
        $this->assertSame(ProviderInvitationStatus::Retrying, $row->provider_invitation_status);
        $this->assertSame('unavailable', $row->provider_invitation_error);
        $this->assertNull($row->provider_invitation_link);
        $this->actingAs($this->owner)->getJson('/lists/'.$this->list->id.'/members/'.$row->id.'/invitation')
            ->assertJson(['delivery' => 'retrying', 'retryable' => true, 'link' => null]);
        // members.list says so to owners; a guest sees only that the person has no account yet.
        $statusFor = fn ($viewer): ?string => collect(app(ListMembers::class)->handle($viewer, $this->list))->firstWhere('id', $row->id)['status'] ?? null;
        $this->assertSame('retrying', $statusFor($this->coOwner));
        $this->assertSame('pending_signup', $statusFor($this->guest));

        app(ResendInvitation::class)->handle($this->owner, $row);

        $row->refresh();
        $this->assertSame(ProviderInvitationStatus::Sent, $row->provider_invitation_status);
        $this->assertNull($row->provider_invitation_error);
        $this->provider->assertRequestCount(2, 'create');

        // A later resend asks the provider to resend the same invitation.
        app(ResendInvitation::class)->handle($this->owner, $row);
        $this->provider->assertResent(1, actor: 'sub'.$this->owner->id);
    }

    public function test_a_refusal_retrying_cannot_fix_fails_at_once(): void
    {
        $this->provider->refuseNext('create', ApplicationInvitationError::ApplicationNotEnabled);

        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);

        $row = ListMember::query()->findOrFail((int) $member['id']);
        $this->assertSame(ProviderInvitationStatus::Failed, $row->provider_invitation_status);
        $this->assertSame('application_not_enabled', $row->provider_invitation_error);
        $this->actingAs($this->owner)->getJson('/lists/'.$this->list->id.'/members/'.$row->id.'/invitation')
            ->assertJson(['delivery' => 'failed', 'retryable' => false]);
    }

    public function test_removing_a_pending_member_revokes_the_provider_invitation(): void
    {
        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);
        $row = ListMember::query()->findOrFail((int) $member['id']);

        app(RemoveMember::class)->handle($this->coOwner, $row);

        $this->provider->assertRevoked(1, actor: 'sub'.$this->coOwner->id);
        $this->assertNull($row->refresh()->provider_invitation_link);
        $this->assertSame('revoked', $this->provider->invitation(1)['status'] ?? null);
    }

    public function test_a_delayed_revoke_leaves_a_re_invitation_of_the_same_address_alone(): void
    {
        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);
        $row = ListMember::query()->findOrFail((int) $member['id']);
        $this->assertSame(1, $row->provider_invitation_id);

        // The removal's revoke is held up (a provider outage); meanwhile the owner invites the address again.
        // Only MemberRemoved is held back; InvitationRequested still reaches SendInvitation.
        Event::fake([MemberRemoved::class]);
        app(RemoveMember::class)->handle($this->owner, $row);
        $stale = $this->removals()[0];
        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);
        $row->refresh();
        $this->assertNull($row->removed_at);
        $this->assertSame(1, $row->provider_invitation_id, 'The re-invitation resent the same provider invitation.');

        app(RevokeProviderInvitation::class)->handle($stale);

        $this->assertNotSame('revoked', $this->provider->invitation(1)['status'] ?? null);
        $this->assertSame([], $this->provider->calls('revoke'));
        $this->assertNotNull($row->refresh()->provider_invitation_link);
    }

    public function test_a_stale_revoke_after_a_second_removal_revokes_only_the_invitation_it_ended(): void
    {
        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);
        $row = ListMember::query()->findOrFail((int) $member['id']);

        Event::fake([MemberRemoved::class]);
        app(RemoveMember::class)->handle($this->owner, $row);

        // The provider lost invitation 1, so the re-invitation is a new one (2), which is removed in turn.
        $this->provider->refuseNext('resend', ApplicationInvitationError::InvitationNotFound);
        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);
        $this->assertSame(2, $row->refresh()->provider_invitation_id);
        app(RemoveMember::class)->handle($this->owner, $row);
        [$first, $second] = $this->removals();

        // The first removal's revoke arrives late: it ends invitation 1 and leaves 2 and its link alone.
        app(RevokeProviderInvitation::class)->handle($first);
        $this->assertSame([1], array_column($this->provider->calls('revoke'), 'invitation_id'));
        $this->assertNotSame('revoked', $this->provider->invitation(2)['status'] ?? null);
        $this->assertNotNull($row->refresh()->provider_invitation_link);

        app(RevokeProviderInvitation::class)->handle($second);
        $this->assertSame('revoked', $this->provider->invitation(2)['status'] ?? null);
        $this->assertNull($row->refresh()->provider_invitation_link);
    }

    public function test_an_invitation_created_while_the_removal_was_in_flight_is_still_revoked(): void
    {
        $this->provider->refuseNext('create', ApplicationInvitationError::Unavailable);
        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);
        $row = ListMember::query()->findOrFail((int) $member['id']);
        $this->assertNull($row->provider_invitation_id);

        // The removal loaded the row before the in-flight create stored its invitation, so its
        // event carries none; the invitation lands on the (still removed) row just after.
        Event::fake([MemberRemoved::class]);
        app(RemoveMember::class)->handle($this->owner, $row);
        $issued = $this->provider->create('sub'.$this->owner->id, 'pending@example.test');
        $row->forceFill(['provider_invitation_id' => $issued->id, 'provider_invitation_link' => $issued->link()])->save();

        app(RevokeProviderInvitation::class)->handle($this->removals()[0]);

        $this->assertSame('revoked', $this->provider->invitation($issued->id)['status'] ?? null);
        $this->assertNull($row->refresh()->provider_invitation_link);
    }

    public function test_a_member_removed_while_the_provider_was_issuing_gets_no_link_and_the_invitation_is_revoked(): void
    {
        // The owner removes the pending member while the provider is still creating the invitation.
        $owner = $this->owner;
        $this->app->instance(ApplicationInvitations::class, new class($this->provider, function () use ($owner): void {
            app(RemoveMember::class)->handle($owner, ListMember::query()->where('email', 'pending@example.test')->firstOrFail());
        }) implements ApplicationInvitations
        {

            public function __construct(private readonly ApplicationInvitations $inner, private readonly Closure $during) {}

            public function create(string $actorSubject, #[SensitiveParameter] string $email): IssuedInvitation
            {
                ($this->during)();

                return $this->inner->create($actorSubject, $email);
            }

            public function resend(string $actorSubject, int $invitationId): IssuedInvitation
            {
                return $this->inner->resend($actorSubject, $invitationId);
            }

            public function revoke(string $actorSubject, int $invitationId): RevokedInvitation
            {
                return $this->inner->revoke($actorSubject, $invitationId);
            }

            public function status(string $actorSubject, int $invitationId): InvitationStatus
            {
                return $this->inner->status($actorSubject, $invitationId);
            }

            public function authority(string $actorSubject): InviteAuthority
            {
                return $this->inner->authority($actorSubject);
            }
        });

        $member = app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']);

        $row = ListMember::query()->findOrFail((int) $member['id']);
        $this->assertNotNull($row->removed_at);
        $this->assertSame(1, $row->provider_invitation_id);
        $this->assertNull($row->provider_invitation_link);
        $this->provider->assertRevoked(1, actor: 'sub'.$this->owner->id);
    }

    public function test_the_same_address_on_two_lists_shares_one_provider_invitation(): void
    {
        $first = $this->pendingRow(app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']));
        $firstLink = (string) $first->provider_invitation_link;
        [$otherOwner, $otherList] = $this->otherList();

        $second = $this->pendingRow(app(InviteMember::class)->handle($otherOwner, $otherList, ['email' => 'pending@example.test']));

        // No second create, which would have superseded the first list's invitation.
        $this->provider->assertRequestCount(1, 'create');
        $this->provider->assertResent(1, actor: 'sub'.$otherOwner->id);
        $this->assertSame('pending', $this->provider->invitation(1)['status'] ?? null);
        $first->refresh();
        $this->assertSame(1, $first->provider_invitation_id);
        $this->assertSame(1, $second->provider_invitation_id);
        $this->assertSame(ProviderInvitationStatus::Sent, $first->provider_invitation_status);
        // The resend replaced the first link; only the one who asked holds the new one.
        $this->assertNotSame($firstLink, $second->provider_invitation_link);
        $this->assertSame($this->provider->invitation(1)['link'] ?? null, $second->provider_invitation_link);
        $this->assertNull($first->provider_invitation_link);
        $this->assertSame($this->owner->id, $first->provider_invitation_actor_id);
        $this->actingAs($this->owner)->getJson('/lists/'.$this->list->id.'/members/'.$first->id.'/invitation')
            ->assertJson(['delivery' => 'sent', 'link' => null]);

        // A resend from the first list reissues the same invitation, and the link moves there.
        app(ResendInvitation::class)->handle($this->owner, $first);
        $this->provider->assertRequestCount(1, 'create');
        $this->assertSame($this->provider->invitation(1)['link'] ?? null, $first->refresh()->provider_invitation_link);
        $this->assertNull($second->refresh()->provider_invitation_link);
    }

    public function test_one_inviter_on_two_lists_keeps_the_working_link_on_both(): void
    {
        $first = $this->pendingRow(app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']));
        $secondList = WishList::factory()->ownedBy($this->owner)->create(['title' => 'Holiday list', 'occasion' => 'christmas']);

        $second = $this->pendingRow(app(InviteMember::class)->handle($this->owner, $secondList, ['email' => 'pending@example.test']));

        $link = $this->provider->invitation(1)['link'] ?? null;
        $this->assertSame($link, $second->provider_invitation_link);
        $this->assertSame($link, $first->refresh()->provider_invitation_link);
    }

    public function test_removing_the_address_from_one_list_leaves_the_invitation_for_the_other(): void
    {
        $first = $this->pendingRow(app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']));
        [$otherOwner, $otherList] = $this->otherList();
        $second = $this->pendingRow(app(InviteMember::class)->handle($otherOwner, $otherList, ['email' => 'pending@example.test']));

        app(RemoveMember::class)->handle($otherOwner, $second);

        $this->assertSame([], $this->provider->calls('revoke'));
        $this->assertSame('pending', $this->provider->invitation(1)['status'] ?? null);
        $this->assertNull($second->refresh()->provider_invitation_link);

        // The last list to drop the address ends the invitation.
        app(RemoveMember::class)->handle($this->owner, $first);
        $this->provider->assertRevoked(1, actor: 'sub'.$this->owner->id);
        $this->assertSame('revoked', $this->provider->invitation(1)['status'] ?? null);
    }

    public function test_an_address_whose_earlier_invitation_was_revoked_gets_a_new_one(): void
    {
        $first = $this->pendingRow(app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']));
        app(RemoveMember::class)->handle($this->owner, $first);
        [$otherOwner, $otherList] = $this->otherList();

        $second = $this->pendingRow(app(InviteMember::class)->handle($otherOwner, $otherList, ['email' => 'pending@example.test']));

        $this->provider->assertRequestCount(2, 'create');
        $this->assertSame(2, $second->provider_invitation_id);
        $this->assertSame(ProviderInvitationStatus::Sent, $second->provider_invitation_status);
        $this->assertSame(1, $first->refresh()->provider_invitation_id, 'A removed row keeps the invitation it ended.');
    }

    public function test_a_resend_from_another_list_cannot_slip_in_between_a_revokes_check_and_its_call(): void
    {
        $first = $this->pendingRow(app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']));
        [$otherOwner, $otherList] = $this->otherList();
        $second = null;
        // The removal's revoke has found no other list waiting and is calling the provider when
        // another owner invites the same address; that worker's issue would resend invitation 1.
        $this->hookBefore('revoke', function () use ($otherOwner, $otherList, &$second): void {
            $second = $this->pendingRow(app(InviteMember::class)->handle($otherOwner, $otherList, ['email' => 'pending@example.test']));
        });

        app(RemoveMember::class)->handle($this->owner, $first);

        // It waited for the address instead of resending the invitation being revoked.
        $this->assertInstanceOf(ListMember::class, $second);
        $this->assertSame([], $this->provider->calls('resend'));
        $this->assertSame('revoked', $this->provider->invitation(1)['status'] ?? null);
        $second->refresh();
        $this->assertSame(ProviderInvitationStatus::Retrying, $second->provider_invitation_status);
        $this->assertSame('concurrent_invitation', $second->provider_invitation_error);

        // Its retry finds invitation 1 revoked and creates the address a working one.
        app(SendInvitation::class)->handle(new InvitationRequested($second, $otherList, $otherOwner));
        $second->refresh();
        $this->assertSame(2, $second->provider_invitation_id);
        $this->assertSame(ProviderInvitationStatus::Sent, $second->provider_invitation_status);
        $this->assertSame('pending', $this->provider->invitation(2)['status'] ?? null);
    }

    public function test_a_revoke_waits_while_another_worker_holds_the_address(): void
    {
        $row = $this->pendingRow(app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']));
        Event::fake([MemberRemoved::class]);
        app(RemoveMember::class)->handle($this->owner, $row);
        $removal = $this->removals()[0];

        app(AddressInvitations::class)->exclusively('pending@example.test', fn () => app(RevokeProviderInvitation::class)->handle($removal));
        $this->assertSame([], $this->provider->calls('revoke'));

        // The released job's retry, once the address is free.
        app(RevokeProviderInvitation::class)->handle($removal);
        $this->provider->assertRevoked(1, actor: 'sub'.$this->owner->id);
    }

    public function test_a_member_re_invited_while_the_revoke_waits_for_the_address_keeps_the_invitation(): void
    {
        $row = $this->pendingRow(app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test']));
        Event::fake([MemberRemoved::class]);
        app(RemoveMember::class)->handle($this->owner, $row);
        $removal = $this->removals()[0];

        // While the revoke waits for the address, the owner invites the same person again: the
        // row is restored and its invitation resent before the revoke gets the lock.
        $this->app->instance(AddressInvitations::class, new class(fn () => app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'pending@example.test'])) extends AddressInvitations
        {
            private ?Closure $whileWaiting;

            public function __construct(Closure $whileWaiting)
            {
                parent::__construct(app(ApplicationInvitations::class), waitSeconds: 0);
                $this->whileWaiting = $whileWaiting;
            }

            public function exclusively(#[SensitiveParameter] string $email, #[SensitiveParameter] Closure $work): mixed
            {
                $otherWorker = $this->whileWaiting;
                $this->whileWaiting = null;
                if ($otherWorker !== null) {
                    $otherWorker();
                }

                return parent::exclusively($email, $work);
            }
        });

        app(RevokeProviderInvitation::class)->handle($removal);

        $row->refresh();
        $this->assertNull($row->removed_at);
        $this->provider->assertResent(1, actor: 'sub'.$this->owner->id);
        $this->assertSame([], $this->provider->calls('revoke'));
        $invitation = $this->provider->invitation(1);
        $this->assertNotNull($invitation);
        $this->assertSame('pending', $invitation['status']);
        $this->assertSame($invitation['link'], $row->provider_invitation_link);
    }

    /** Run $during once, just before the fake provider's next $operation call. */
    private function hookBefore(string $operation, Closure $during): void
    {
        $this->app->instance(ApplicationInvitations::class, new class($this->provider, $operation, $during) implements ApplicationInvitations
        {
            private bool $ran = false;

            public function __construct(private readonly ApplicationInvitations $inner, private readonly string $operation, private readonly Closure $during) {}

            private function before(string $operation): void
            {
                if ($operation === $this->operation && ! $this->ran) {
                    $this->ran = true;
                    ($this->during)();
                }
            }

            public function create(string $actorSubject, #[SensitiveParameter] string $email): IssuedInvitation
            {
                $this->before('create');

                return $this->inner->create($actorSubject, $email);
            }

            public function resend(string $actorSubject, int $invitationId): IssuedInvitation
            {
                $this->before('resend');

                return $this->inner->resend($actorSubject, $invitationId);
            }

            public function revoke(string $actorSubject, int $invitationId): RevokedInvitation
            {
                $this->before('revoke');

                return $this->inner->revoke($actorSubject, $invitationId);
            }

            public function status(string $actorSubject, int $invitationId): InvitationStatus
            {
                return $this->inner->status($actorSubject, $invitationId);
            }

            public function authority(string $actorSubject): InviteAuthority
            {
                return $this->inner->authority($actorSubject);
            }
        });
    }

    /** @param  array<string, mixed>  $member */
    private function pendingRow(array $member): ListMember
    {
        return ListMember::query()->findOrFail((int) $member['id']);
    }

    /** @return array{0: User, 1: WishList} */
    private function otherList(): array
    {
        $owner = $this->person('Paula Parent', 'paula@example.test');

        return [$owner, WishList::factory()->ownedBy($owner)->create(['title' => 'Shower list', 'occasion' => 'baby_shower'])];
    }

    /** @return list<MemberRemoved> */
    private function removals(): array
    {
        return array_values(Event::dispatched(MemberRemoved::class)->map(fn (array $args): MemberRemoved => $args[0])->all());
    }
}
