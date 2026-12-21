<?php

namespace Tests\Feature\Api;

use App\Api\V1\Handlers\MemberHandler;
use App\Api\V1\Mcp\CodeMode;
use App\Api\V1\Operations;
use App\Api\V1\Scopes;
use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\ListEventType;
use App\Models\ListEvent;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

final class AdminSetupTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private CensusFixture $fixture;

    private mixed $authority = true;

    private bool $unavailable = false;

    private ?string $inactiveSubject = null;

    /** @var array<string, mixed> */
    private array $statusOverrides = [];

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
        $this->fixture = CensusFixture::seed();
        $this->admin = User::factory()->create();
        $this->admin->forceFill(['oauth_provider' => 'example-id', 'oauth_subject' => 'admin-subject'])->save();
        Http::preventStrayRequests();
        Http::fake(['https://identity.example.test/api/reconciliation/identity-status' => fn (ClientRequest $request) => Http::response(array_replace([
            'contract_version' => 1, 'active' => $request['subject'] !== $this->inactiveSubject, 'subject' => $request['subject'],
            'credential_version' => 0, 'recovery_epoch' => 1,
            'provider_administrator' => $request['subject'] === 'admin-subject' ? $this->authority : false,
        ], $this->statusOverrides), $this->unavailable ? 503 : 200)]);
        Passport::actingAs($this->admin, Scopes::mcp());
    }

    public function test_non_admins_cannot_discover_or_call_admin_operations_on_any_agent_surface(): void
    {
        $this->authority = false;
        $tools = $this->rpc('tools/list')->json('result.tools');
        $this->assertStringNotContainsString('admin_', json_encode($tools, JSON_THROW_ON_ERROR));
        $this->rpc('tools/call', ['name' => CodeMode::SEARCH, 'arguments' => ['query' => 'admin']])->assertJsonPath('result.structuredContent.operations', []);
        $this->withToken('test-token')->getJson('/api/v1/context')->assertOk()->assertDontSee('admin.');
        $this->withToken('test-token')->get('/api/v1/client.ts')->assertOk()->assertDontSee('admin.');
        $this->getJson('/api/openapi.json')->assertOk()->assertDontSee('/admin/');
        $this->withToken('test-token')->postJson('/api/v1/admin/users/'.$this->fixture->owner->id.'/lists', ['title' => 'No', 'occasion' => 'other'])->assertForbidden();
        $this->rpc('tools/call', ['name' => 'admin_lists_create', 'arguments' => ['user' => $this->fixture->owner->id, 'title' => 'No', 'occasion' => 'other']])->assertJsonPath('error.code', -32602);
        $this->assertDatabaseMissing('wish_lists', ['title' => 'No']);
    }

    public function test_admin_discovery_and_execution_require_current_authority_and_credential_scopes(): void
    {
        $names = array_column($this->rpc('tools/list')->json('result.tools'), 'name');
        foreach (Operations::definitions() as $operation) {
            if (str_starts_with($operation->id, 'admin.') && ! $operation->effect->readOnly()) {
                $this->assertContains($operation->mcpName(), $names);
            }
        }
        $this->rpc('tools/call', ['name' => 'context_get'])->assertJsonPath('result.structuredContent.data.available.1', 'admin.users.search');
        Passport::actingAs($this->admin, ['mcp:use', 'lists:read']);
        $this->assertNotContains('admin_lists_create', array_column($this->rpc('tools/list')->json('result.tools'), 'name'));
        $this->withToken('test-token')->postJson('/api/v1/admin/users/'.$this->fixture->owner->id.'/lists', ['title' => 'No', 'occasion' => 'other'])->assertForbidden();

        Passport::actingAs($this->admin, Scopes::mcp());
        $this->authority = false;
        $this->assertNotContains('admin_lists_create', array_column($this->rpc('tools/list')->json('result.tools'), 'name'));
        foreach (['true', 1, null] as $invalid) {
            $this->authority = $invalid;
            $this->withToken('test-token')->getJson('/api/v1/admin/users?q=Olive')->assertForbidden();
        }
        $this->authority = true;
        $this->unavailable = true;
        $this->withToken('test-token')->getJson('/api/v1/admin/users?q=Olive')->assertForbidden();
        $this->withToken('test-token')->getJson('/api/v1/lists')->assertOk();
    }

    public function test_user_search_treats_underscore_percent_backslash_and_the_escape_character_literally(): void
    {
        $make = function (string $name, string $email): User {
            $user = User::factory()->create(['name' => $name, 'email' => $email]);
            $user->forceFill(['oauth_provider' => 'example-id', 'oauth_subject' => 'subject-'.$user->id])->save();

            return $user;
        };
        $underscore = $make('Ann Smith', 'ann_smith@example.test');
        $make('Ann Xsmith', 'annxsmith@example.test');
        $percent = $make('Half 50% Off', 'half@example.test');
        $make('Half 500 Off', 'fivehundred@example.test');
        $backslash = $make('Back\\slash', 'back@example.test');
        $bang = $make('Wow!Yes', 'wow@example.test');
        $make('WowXYes', 'wowx@example.test');

        $ids = fn (string $q): array => array_column($this->withToken('test-token')->getJson('/api/v1/admin/users?q='.rawurlencode($q))->assertOk()->json('data'), 'id');

        $this->assertSame([$underscore->id], $ids('ann_smith'));
        $this->assertSame([$percent->id], $ids('50%'));
        $this->assertSame([$backslash->id], $ids('Back\\slash'));
        $this->assertSame([$bang->id], $ids('Wow!Y'));
        $this->assertSame([], $ids('_nn_'));
    }

    public function test_admin_creates_for_the_selected_owner_and_mcp_item_writes_are_audited_to_the_actual_admin(): void
    {
        $owner = $this->fixture->owner;
        $this->withToken('test-token')->getJson('/api/v1/admin/users?q=Olive')->assertOk()->assertJsonPath('data.0.id', $owner->id);
        $created = $this->rpc('tools/call', ['name' => 'admin_lists_create', 'arguments' => ['user' => $owner->id, 'title' => 'Birthday setup', 'occasion' => 'birthday']]);
        $listId = $created->json('result.structuredContent.data.id');
        $this->assertIsString($listId, json_encode($created->json(), JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('list_members', ['list_id' => $listId, 'user_id' => $owner->id, 'role' => 'owner']);
        $this->assertDatabaseMissing('list_members', ['list_id' => $listId, 'user_id' => $this->admin->id]);
        $item = $this->rpc('tools/call', ['name' => 'admin_items_create', 'arguments' => ['user' => $owner->id, 'list' => $listId, 'name' => 'Blue teapot']]);
        $itemId = $item->json('result.structuredContent.data.id');
        $this->assertIsString($itemId, json_encode($item->json(), JSON_THROW_ON_ERROR));
        $base = '/api/v1/admin/users/'.$owner->id;
        $this->withToken('test-token')->putJson($base.'/lists/'.$listId, ['title' => 'Updated setup'])->assertOk();
        $this->putJson($base.'/items/'.$itemId, ['quantity' => 2])->assertOk()->assertJsonPath('data.quantity', 2);
        $this->postJson($base.'/lists/'.$listId.'/items/reorder', ['item_ids' => [$itemId]])->assertOk();
        $this->getJson($base.'/lists')->assertOk()->assertSee('Updated setup');
        $this->deleteJson($base.'/items/'.$itemId)->assertOk();
        $events = ListEvent::query()->where('list_id', $listId)->where('type', ListEventType::AdminSetup)->get();
        $this->assertCount(6, $events);
        foreach ($events as $event) {
            $this->assertSame($this->admin->id, $event->actor_id);
            $this->assertSame($owner->id, $event->data['owner_id']);
        }
    }

    public function test_admin_invites_people_as_the_selected_owner_and_the_call_is_audited_to_the_admin(): void
    {
        Event::fake([InvitationRequested::class]);
        $f = $this->fixture;
        $invited = $this->rpc('tools/call', ['name' => 'admin_members_invite', 'arguments' => [
            'user' => $f->owner->id, 'list' => $f->list->id, 'emails' => ['new.person@example.test', $f->owner->email], 'note' => 'From Olive',
        ]]);
        $this->assertFalse((bool) $invited->json('result.isError'), json_encode($invited->json(), JSON_THROW_ON_ERROR));
        $invited->assertJsonPath('result.structuredContent.data.failed.0.code', 'already_member');
        $this->assertDatabaseHas('list_members', ['list_id' => $f->list->id, 'email' => 'new.person@example.test', 'invited_by_id' => $f->owner->id, 'role' => 'guest']);
        $this->assertDatabaseMissing('list_members', ['list_id' => $f->list->id, 'user_id' => $this->admin->id]);
        Event::assertDispatched(InvitationRequested::class, fn (InvitationRequested $event): bool => $event->inviter->is($f->owner) && $event->note === 'From Olive');

        $audit = ListEvent::query()->where('list_id', $f->list->id)->where('type', ListEventType::AdminSetup)->sole();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame(['operation' => 'members.invite', 'owner_id' => $f->owner->id], $audit->data);

        // Nobody invited: 422, and nothing to audit.
        $this->withToken('test-token')->postJson('/api/v1/admin/users/'.$f->owner->id.'/lists/'.$f->list->id.'/members', ['emails' => [$f->owner->email]])
            ->assertStatus(422)->assertJsonPath('data.failed.0.code', 'already_member');
        $this->assertSame(1, ListEvent::query()->where('type', ListEventType::AdminSetup)->count());
    }

    public function test_admin_lists_members_invites_a_co_owner_and_changes_a_role_over_mcp_all_audited(): void
    {
        Event::fake([InvitationRequested::class]);
        $f = $this->fixture;
        $call = fn (string $tool, array $arguments) => $this->rpc('tools/call', ['name' => $tool, 'arguments' => ['user' => $f->owner->id, 'list' => $f->list->id] + $arguments]);

        // A read: reached through call_operation, as every read is in the core listing.
        $listed = $this->rpc('tools/call', ['name' => CodeMode::CALL, 'arguments' => ['name' => 'admin_members_list', 'input' => ['user' => $f->owner->id, 'list' => $f->list->id]]]);
        $this->assertFalse((bool) $listed->json('result.isError'), json_encode($listed->json(), JSON_THROW_ON_ERROR));
        $this->assertContains('pending@example.test', array_column((array) $listed->json('result.structuredContent.result.data'), 'email'));

        $call('admin_members_invite', ['emails' => ['co@example.test'], 'role' => 'owner'])->assertJsonPath('result.structuredContent.data.members.0.role', 'owner');
        $call('admin_members_update', ['member' => $f->pendingMember->id, 'role' => 'owner'])->assertJsonPath('result.structuredContent.data.role', 'owner');
        $refused = $call('admin_members_update', ['member' => $f->guestMember->id, 'role' => 'admin']);
        $refused->assertJsonPath('error.code', -32602);
        $this->assertSame('guest', $f->guestMember->refresh()->role->value);

        $audits = ListEvent::query()->where('type', ListEventType::AdminSetup)->orderBy('id')->get();
        $this->assertSame(['members.invite', 'members.update'], $audits->pluck('data.operation')->all());
        $this->assertSame([$this->admin->id, $this->admin->id], $audits->pluck('actor_id')->all());
        $change = ListEvent::query()->where('type', ListEventType::MemberRoleChanged)->sole();
        $this->assertSame($f->owner->id, $change->actor_id, 'The role change itself is the owner\'s, like every admin write.');
    }

    public function test_admin_changes_roles_only_for_an_owner_of_the_named_list(): void
    {
        $f = $this->fixture;
        $path = fn (User $as): string => '/api/v1/admin/users/'.$as->id.'/lists/'.$f->list->id.'/members/'.$f->pendingMember->id;
        $this->withToken('test-token')->putJson($path($f->guest), ['role' => 'owner'])->assertForbidden();
        $this->putJson($path($f->outsider), ['role' => 'owner'])->assertNotFound();
        $this->authority = false;
        $this->putJson($path($f->owner), ['role' => 'owner'])->assertForbidden();
        $this->assertSame('guest', $f->pendingMember->refresh()->role->value);
        $this->assertSame(0, ListEvent::query()->where('type', ListEventType::AdminSetup)->count());
    }

    public function test_admin_invites_only_for_an_owner_of_the_named_list(): void
    {
        Event::fake([InvitationRequested::class]);
        $f = $this->fixture;
        $this->withToken('test-token')->postJson('/api/v1/admin/users/'.$f->guest->id.'/lists/'.$f->list->id.'/members', ['emails' => ['x@example.test']])->assertForbidden();
        $this->postJson('/api/v1/admin/users/'.$f->outsider->id.'/lists/'.$f->list->id.'/members', ['emails' => ['x@example.test']])->assertNotFound();
        $this->authority = false;
        $this->postJson('/api/v1/admin/users/'.$f->owner->id.'/lists/'.$f->list->id.'/members', ['emails' => ['x@example.test']])->assertForbidden();
        $this->assertDatabaseMissing('list_members', ['email' => 'x@example.test']);
        Event::assertNotDispatched(InvitationRequested::class);
    }

    public function test_members_invite_tells_an_administrator_off_the_list_403_and_a_stranger_still_404(): void
    {
        Event::fake([InvitationRequested::class]);
        $f = $this->fixture;
        $path = '/api/v1/lists/'.$f->list->id.'/members';
        $this->withToken('test-token')->postJson($path, ['emails' => ['x@example.test']])
            ->assertForbidden()->assertJsonPath('message', MemberHandler::ADMINISTRATOR_OFF_LIST);
        $this->rpc('tools/call', ['name' => 'members_invite', 'arguments' => ['list' => $f->list->id, 'emails' => ['x@example.test']]])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', MemberHandler::ADMINISTRATOR_OFF_LIST);

        // Without administrator authority the same caller is a stranger: the list stays unconfirmed.
        $this->authority = false;
        $this->withToken('test-token')->postJson($path, ['emails' => ['x@example.test']])->assertNotFound();
        $this->assertDatabaseMissing('list_members', ['email' => 'x@example.test']);
        Event::assertNotDispatched(InvitationRequested::class);
    }

    public function test_authority_must_match_the_bound_subject_and_active_local_provider_account(): void
    {
        foreach ([['subject' => 'someone-else'], ['active' => false], ['contract_version' => 2], ['credential_version' => '0'], ['recovery_epoch' => 0]] as $invalid) {
            $this->statusOverrides = $invalid;
            $this->withToken('test-token')->getJson('/api/v1/admin/users?q=Olive')->assertForbidden();
        }
        $this->statusOverrides = [];
        foreach ([['oauth_provider' => 'untrusted-id'], ['disabled_at' => now()], ['oauth_subject' => '']] as $invalid) {
            $this->admin->forceFill(['oauth_provider' => 'example-id', 'oauth_subject' => 'admin-subject', 'disabled_at' => null, ...$invalid])->save();
            $this->withToken('test-token')->getJson('/api/v1/admin/users?q=Olive')->assertForbidden();
        }
    }

    public function test_admin_reads_and_writes_keep_owner_privacy_and_validate_the_named_owner_relationship(): void
    {
        $f = $this->fixture;
        $base = '/api/v1/admin/users/'.$f->owner->id;
        foreach ([$base.'/lists', $base.'/lists/'.$f->list->id] as $path) {
            $response = $this->withToken('test-token')->getJson($path)->assertOk();
            $content = $response->getContent();
            $this->assertIsString($content);
            foreach (CensusFixture::FORBIDDEN_PATTERNS as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $content);
            }
        }
        $updated = $this->putJson($base.'/items/'.$f->claimedItem->id, ['name' => 'New teapot'])->assertOk();
        $content = $updated->getContent();
        $this->assertIsString($content);
        foreach (CensusFixture::FORBIDDEN_PATTERNS as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $content);
        }
        $guestBase = '/api/v1/admin/users/'.$f->guest->id;
        $this->getJson($guestBase.'/lists/'.$f->list->id)->assertForbidden();
        $this->postJson($guestBase.'/lists/'.$f->list->id.'/items', ['name' => 'Hijack'])->assertForbidden();
        $this->putJson($guestBase.'/items/'.$f->claimedItem->id, ['name' => 'Hijack'])->assertForbidden();
        $this->deleteJson($guestBase.'/items/'.$f->claimedItem->id)->assertForbidden();
        $this->postJson($guestBase.'/lists/'.$f->list->id.'/items/reorder', ['item_ids' => []])->assertForbidden();
        ListMember::query()->where('list_id', $f->list->id)->where('user_id', $f->owner->id)->update(['removed_at' => now()]);
        $this->getJson($base.'/lists/'.$f->list->id)->assertNotFound();
    }

    public function test_admin_changes_roll_back_if_their_audit_cannot_be_recorded(): void
    {
        $before = WishList::query()->count();
        ListEvent::creating(static function (ListEvent $event): void {
            if ($event->type === ListEventType::AdminSetup) {
                throw new \RuntimeException('Synthetic audit failure');
            }
        });
        $this->withToken('test-token')->postJson('/api/v1/admin/users/'.$this->fixture->owner->id.'/lists', ['title' => 'Must roll back', 'occasion' => 'other'])->assertStatus(500);
        $this->assertSame($before, WishList::query()->count());
    }

    public function test_admin_invitations_roll_back_and_are_never_sent_if_their_audit_cannot_be_recorded(): void
    {
        Queue::fake();
        ListEvent::creating(static function (ListEvent $event): void {
            if ($event->type === ListEventType::AdminSetup) {
                throw new \RuntimeException('Synthetic audit failure');
            }
        });
        $f = $this->fixture;
        $this->withToken('test-token')->postJson('/api/v1/admin/users/'.$f->owner->id.'/lists/'.$f->list->id.'/members', ['emails' => ['rolled.back@example.test']])->assertStatus(500);
        $this->assertDatabaseMissing('list_members', ['email' => 'rolled.back@example.test']);
        $this->assertDatabaseMissing('list_events', ['list_id' => $f->list->id, 'type' => ListEventType::MemberInvited->value]);
        Queue::assertNothingPushed();
    }

    public function test_a_target_whose_provider_access_ended_cannot_receive_admin_setup(): void
    {
        $this->inactiveSubject = $this->fixture->owner->oauth_subject;
        $this->withToken('test-token')->postJson('/api/v1/admin/users/'.$this->fixture->owner->id.'/lists', ['title' => 'Inactive target', 'occasion' => 'other'])->assertNotFound();
        $this->assertDatabaseMissing('wish_lists', ['title' => 'Inactive target']);
        $this->getJson('/api/v1/admin/users/01/lists')->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    private function rpc(string $method, array $params = []): TestResponse
    {
        $init = $this->withToken('test-token')->postJson('/api/v1/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass, 'clientInfo' => ['name' => 'test', 'version' => '1']],
        ])->assertOk();
        $headers = ['Mcp-Protocol-Version' => '2025-06-18', 'Mcp-Session-Id' => $init->headers->get('Mcp-Session-Id')];

        return $this->postJson('/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => $method, 'params' => (object) $params], $headers)->assertOk();
    }
}
