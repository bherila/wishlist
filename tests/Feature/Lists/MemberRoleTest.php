<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\ChangeMemberRole;
use App\Domain\Lists\Actions\ReleaseClaim;
use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\ViewerRole;
use App\Models\Claim;
use App\Models\ListEvent;
use App\Models\ListMember;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\PendingCommand;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

/** members.update / admin.members.update / lists:members role: guest ↔ co-owner, with the list's rules. */
final class MemberRoleTest extends TestCase
{
    use RefreshDatabase;

    private CensusFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = CensusFixture::seed();
    }

    public function test_a_guest_without_claims_becomes_a_co_owner_and_the_change_is_recorded(): void
    {
        $gary = ListMember::query()->where('list_id', $this->f->list->id)->where('user_id', $this->f->otherGuest->id)->sole();
        Claim::query()->where('user_id', $this->f->otherGuest->id)->delete();

        $result = app(ChangeMemberRole::class)->handle($this->f->owner, $gary, ['role' => 'owner']);

        $this->assertSame('owner', $result['role']);
        $this->assertSame(ViewerRole::Owner, ListViewer::for($this->f->otherGuest, $this->f->list)->role);
        $event = ListEvent::query()->where('type', ListEventType::MemberRoleChanged)->sole();
        $this->assertSame(['from' => 'guest', 'to' => 'owner'], $event->data);
        $this->assertSame($this->f->owner->id, $event->actor_id);

        // The same role again changes and records nothing.
        app(ChangeMemberRole::class)->handle($this->f->owner, $gary->refresh(), ['role' => 'owner']);
        $this->assertSame(1, ListEvent::query()->where('type', ListEventType::MemberRoleChanged)->count());
    }

    public function test_a_guest_holding_claims_is_not_made_an_owner_until_they_release_them(): void
    {
        try {
            app(ChangeMemberRole::class)->handle($this->f->owner, $this->f->guestMember, ['role' => 'owner']);
            $this->fail('A claimer was made an owner.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('They have 2 claims on this list', (string) collect($exception->errors())->flatten()->first());
        }
        $this->assertSame('guest', $this->f->guestMember->refresh()->role->value);

        app(ReleaseClaim::class)->handle($this->f->guest, $this->f->claimedItem);
        app(ReleaseClaim::class)->handle($this->f->guest, $this->f->overClaimedItem);
        $this->assertSame('owner', app(ChangeMemberRole::class)->handle($this->f->owner, $this->f->guestMember->refresh(), ['role' => 'owner'])['role']);
    }

    public function test_an_owner_becomes_a_guest_only_while_another_owner_remains(): void
    {
        $oscar = ListMember::query()->where('list_id', $this->f->list->id)->where('user_id', $this->f->coOwner->id)->sole();
        $olive = ListMember::query()->where('list_id', $this->f->list->id)->where('user_id', $this->f->owner->id)->sole();

        $this->assertSame('guest', app(ChangeMemberRole::class)->handle($this->f->owner, $oscar, ['role' => 'guest'])['role']);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('A list needs at least one owner.');
        app(ChangeMemberRole::class)->handle($this->f->owner, $olive, ['role' => 'guest']);
    }

    public function test_only_an_owner_changes_roles_and_a_removed_member_or_bad_role_is_refused(): void
    {
        $this->assertThrows(fn () => app(ChangeMemberRole::class)->handle($this->f->guest, $this->f->pendingMember, ['role' => 'owner']), AuthorizationException::class);
        $this->assertThrows(fn () => app(ChangeMemberRole::class)->handle($this->f->owner, $this->f->pendingMember, ['role' => 'admin']), ValidationException::class);
        $this->f->pendingMember->forceFill(['removed_at' => now()])->save();
        $this->assertThrows(fn () => app(ChangeMemberRole::class)->handle($this->f->owner, $this->f->pendingMember, ['role' => 'owner']), ModelNotFoundException::class);
    }

    public function test_members_update_and_a_co_owner_invitation_over_rest(): void
    {
        Event::fake([InvitationRequested::class]);
        Passport::actingAs($this->f->owner, ['members:read', 'members:write']);
        $base = '/api/v1/lists/'.$this->f->list->id.'/members';

        $this->withToken('test-token')->putJson($base.'/'.$this->f->pendingMember->id, ['role' => 'owner'])->assertOk()->assertJsonPath('data.role', 'owner');
        $this->putJson($base.'/'.$this->f->guestMember->id, ['role' => 'owner'])->assertStatus(422);
        $this->postJson($base, ['emails' => ['co@example.test'], 'role' => 'owner'])->assertCreated()->assertJsonPath('data.members.0.role', 'owner');

        Passport::actingAs($this->f->guest, ['members:read', 'members:write']);
        $this->putJson($base.'/'.$this->f->pendingMember->id, ['role' => 'guest'])->assertForbidden();
    }

    public function test_the_console_command_shows_invites_and_changes_roles_as_the_owner(): void
    {
        Event::fake([InvitationRequested::class]);
        $list = $this->f->list->id;
        $admin = User::factory()->create(['email' => 'admin@example.test']);

        $this->members(['list' => $list])->expectsOutputToContain('pending@example.test')->assertSuccessful();
        $this->members(['list' => $list, 'action' => 'invite', 'emails' => ['co@example.test'], '--role' => 'owner'])
            ->expectsOutputToContain('invited co@example.test as owner')->assertSuccessful();
        $this->assertDatabaseHas('list_members', ['list_id' => $list, 'email' => 'co@example.test', 'role' => 'owner', 'invited_by_id' => $this->f->owner->id]);

        $this->members(['list' => $list, 'action' => 'role', 'emails' => ['pending@example.test'], '--role' => 'owner', '--admin' => 'admin@example.test'])
            ->expectsOutputToContain('is now owner')->assertSuccessful();
        $this->members(['list' => $list, 'action' => 'role', 'emails' => ['gwen@example.test'], '--role' => 'owner'])
            ->expectsOutputToContain('release them before making them an owner')->assertFailed();
        $this->members(['list' => $list, 'action' => 'role', 'emails' => ['nobody@example.test'], '--role' => 'owner'])->assertFailed();
        $this->members(['list' => 'missing'])->assertFailed();

        $audits = ListEvent::query()->where('type', ListEventType::AdminSetup)->orderBy('id')->get();
        $this->assertSame([
            ['operation' => 'members.invite', 'owner_id' => $this->f->owner->id, 'via' => 'console'],
            ['operation' => 'members.update', 'owner_id' => $this->f->owner->id],
        ], $audits->pluck('data')->all());
        $this->assertSame([null, $admin->id], $audits->pluck('actor_id')->all());
    }

    /** @param  array<string, mixed>  $arguments */
    private function members(array $arguments): PendingCommand
    {
        $command = $this->artisan('lists:members', $arguments);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }
}
