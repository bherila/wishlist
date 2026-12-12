<?php

namespace Tests\Feature\Lists;

use App\Api\V1\Scopes;
use App\Domain\Lists\Actions\AddGift;
use App\Domain\Lists\Actions\CreateItem;
use App\Domain\Lists\Actions\DismissGiftMatch;
use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\Actions\UpdateGift;
use App\Domain\Lists\Actions\UpdateItem;
use App\Domain\Lists\DuplicateCheck\AiSpendLedger;
use App\Domain\Lists\DuplicateCheck\DuplicateCheck;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MatchSource;
use App\Domain\Lists\Projections\Projections;
use App\Models\Gift;
use App\Models\GiftMatch;
use App\Models\Item;
use App\Models\UserAiKey;
use Bherila\GenAiLaravel\Mcp\Models\McpMailbox;
use Bherila\GenAiLaravel\Mcp\Models\McpRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeModel;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

/**
 * The duplicate check: an item the owner adds may be a gift a guest already got. One question per
 * giver, carrying only the item and that giver's gifts; deployment key under budget, then the
 * giver's own key, then the giver's own AI client through their mailbox.
 */
final class DuplicateCheckTest extends TestCase
{
    use RefreshDatabase;

    private CensusFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = CensusFixture::seed();
    }

    public function test_owned_warning_is_private_immediate_and_dismissible(): void
    {
        FakeModel::answers([]);
        $data = app(AddGift::class)->handle($this->f->guest, $this->f->list, ['name' => '  CENSUS  stand mixer ']);
        $this->assertSame([], FakeModel::requests());
        $this->assertSame('Census stand mixer', $data['already_have_warning']['name']);
        $other = Projections::for(ListViewer::for($this->f->otherGuest, $this->f->list))->list();
        $this->assertSame([], array_column($other['gifts'], 'already_have_warning'));
        $this->assertArrayNotHasKey('gifts', Projections::for(ListViewer::for($this->f->owner, $this->f->list))->list());

        Passport::actingAs($this->f->guest, ['claims:write']);
        $this->withToken('test-token')->putJson('/api/v1/gifts/'.$data['id'], ['dismiss_warning' => $data['already_have_warning']['token']])
            ->assertOk()->assertJsonMissingPath('data.already_have_warning');
        $list = Projections::for(ListViewer::for($this->f->guest, $this->f->list))->list();
        $this->assertSame([], array_column($list['gifts'], 'already_have_warning'));
    }

    public function test_model_checks_edited_gift_and_warning_expires_on_entry_change(): void
    {
        FakeModel::answers([['entry_id' => $this->f->alreadyHave->id]]);
        app(UpdateGift::class)->handle($this->f->guest, $this->f->gift, ['name' => 'Kitchen mixer']);
        $this->assertCount(1, FakeModel::requests());
        $this->assertStringContainsString('Kitchen mixer', FakeModel::requests()[0]->body());
        $this->assertStringNotContainsString(CensusFixture::CANARY_ITEM, FakeModel::requests()[0]->body());
        $view = Projections::for(ListViewer::for($this->f->guest, $this->f->list));
        $this->assertSame('Census stand mixer', $view->list()['gifts'][0]['already_have_warning']['name']);
        $this->f->alreadyHave->update(['name' => 'A book']);
        $this->assertArrayNotHasKey('already_have_warning', $view->list()['gifts'][0]);
    }

    public function test_mailbox_answer_does_not_attach_to_a_different_gift_description(): void
    {
        FakeModel::answers([], deploymentKey: false);
        config(['genai.mcp.enabled' => true]);
        app(UpdateGift::class)->handle($this->f->guest, $this->f->gift, ['name' => 'Mixer']);
        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'claims:write']);
        $claim = $this->tool('claim_genai_request', ['queue' => DuplicateCheck::QUEUE])->json('result.structuredContent.request');
        $this->assertIsArray($claim);
        $this->f->gift->update(['name' => 'Boots']);
        $this->tool('complete_genai_request', [
            'request_id' => $claim['id'],
            'lease_token' => $claim['lease_token'],
            'response' => ['text' => '', 'tool_calls' => [['name' => 'report_matches', 'input' => ['matches' => [['entry_id' => $this->f->alreadyHave->id]]]]]],
            'executor' => ['client' => 'test'],
        ])->assertJsonPath('result.isError', false);
        $this->assertSame(0, $this->withoutMockingConsoleOutput()->artisan('genai:mcp:deliver'));
        $this->assertNull($this->f->gift->refresh()->owned_match);
    }

    public function test_a_new_item_is_checked_against_each_givers_gifts_with_the_deployment_key(): void
    {
        $garys = Gift::query()->create(['list_id' => $this->f->list->id, 'user_id' => $this->f->otherGuest->id, 'name' => 'Garden gloves']);
        FakeModel::answers([['gift_id' => $this->f->gift->id, 'reason' => 'Same scarf.']]);

        $item = $this->addItem('Blue wool scarf');

        $requests = FakeModel::requests();
        $this->assertCount(2, $requests, 'One question per giver.');
        $bodies = array_map(static fn ($request): string => $request->body(), $requests);
        $gwens = array_values(array_filter($bodies, fn (string $body): bool => str_contains($body, $this->f->gift->id)))[0];
        $this->assertStringContainsString('Blue wool scarf', $gwens);
        $this->assertStringNotContainsString($garys->id, $gwens, 'A question carries only one giver\'s gifts.');
        foreach (['Gwen', 'Gary', 'Olive', 'Census teapot'] as $absent) {
            $this->assertStringNotContainsString($absent, $gwens, 'No people, no claims, no other items.');
        }
        $this->assertSame('sk-deployment-key', $requests[0]->header('x-api-key')[0]);

        // Gwen's gift matched; Gary's call reported the gift id it was not asked about and is ignored.
        $match = GiftMatch::query()->where('item_id', $item->id)->sole();
        $this->assertSame([$this->f->gift->id, MatchSource::Check, 'Same scarf.'], [$match->gift_id, $match->source, $match->reason]);
        $this->assertSame(2, (int) DB::table('ai_spend')->value('requests'));
        $this->assertSame(2 * 6000, app(AiSpendLedger::class)->spentMicros(), '1000 in at $4/M + 100 out at $20/M = $0.006 each.');

        $this->assertArrayNotHasKey('gift_matches', Projections::for(ListViewer::for($this->f->owner, $this->f->list))->list());
    }

    public function test_edits_to_the_name_notes_or_link_are_checked_and_pairs_already_decided_are_not_asked_again(): void
    {
        FakeModel::answers([]);
        app(UpdateItem::class)->handle($this->f->owner, $this->f->plainItem, ['price_estimate_cents' => 999]);
        $this->assertSame([], FakeModel::requests(), 'A price change is not a new description.');

        // The census fixture already pairs Gwen's gift with the plain item; dismissing keeps it decided.
        app(DismissGiftMatch::class)->handle($this->f->guest, $this->f->match);
        app(UpdateItem::class)->handle($this->f->owner, $this->f->plainItem, ['notes' => 'Any colour']);
        $this->assertSame([], FakeModel::requests());

        app(UpdateItem::class)->handle($this->f->owner, $this->f->partialItem, ['name' => 'Dinner place setting']);
        $this->assertCount(1, FakeModel::requests());
    }

    public function test_other_options_are_part_of_the_question_and_a_change_to_them_asks_again(): void
    {
        FakeModel::answers([]);
        app(UpdateItem::class)->handle($this->f->owner, $this->f->partialItem, ['options' => [['name' => 'DryGuy Force Dry', 'url' => 'https://www.scheels.com/p/force-dry']]]);

        $requests = FakeModel::requests();
        $this->assertCount(1, $requests);
        $this->assertStringContainsString('DryGuy Force Dry', $requests[0]->body());
        $this->assertStringContainsString('scheels.com', $requests[0]->body());
    }

    public function test_over_budget_or_a_failing_deployment_key_falls_back_to_the_givers_own_key(): void
    {
        UserAiKey::query()->create(['user_id' => $this->f->guest->id, 'provider' => 'anthropic', 'api_key' => 'sk-gwens-own-key']);
        FakeModel::answers([['gift_id' => $this->f->gift->id, 'reason' => 'Same.']]);
        DB::table('ai_spend')->insert(['month' => now('UTC')->format('Y-m'), 'cost_micros' => 5_000_000, 'requests' => 1]);

        $this->addItem('Scarf');

        $this->assertSame(['sk-gwens-own-key'], array_map(static fn ($request) => $request->header('x-api-key')[0], FakeModel::requests()));
        $this->assertSame(5_000_000, app(AiSpendLedger::class)->spentMicros(), 'A guest\'s own key is not the deployment\'s spend.');
        $this->assertSame(1, GiftMatch::query()->where('source', MatchSource::Check)->where('reason', 'Same.')->count());

        // Under budget again, but the deployment key is rejected: Gwen's key answers.
        DB::table('ai_spend')->delete();
        FakeModel::rejectDeploymentKey();
        $this->addItem('Hat');
        $this->assertSame(['sk-deployment-key', 'sk-gwens-own-key'], array_map(static fn ($request) => $request->header('x-api-key')[0], FakeModel::requests()));
    }

    public function test_a_check_never_fails_the_owners_edit(): void
    {
        FakeModel::answers([], status: 500);

        $item = $this->addItem('Scarf');

        $this->assertSame('Scarf', $item->name);
        $this->assertSame(0, GiftMatch::query()->where('item_id', $item->id)->count());
    }

    public function test_without_a_key_the_question_waits_in_the_givers_mailbox_for_their_own_agent(): void
    {
        FakeModel::answers([], deploymentKey: false);
        config(['genai.mcp.enabled' => true]);
        $item = $this->addItem('Blue scarf');
        $this->assertSame([], FakeModel::requests());
        $mailbox = McpMailbox::query()->where('owner_id', (string) $this->f->guest->id)->sole();
        $this->assertSame(DuplicateCheck::MAILBOX, $mailbox->name);

        // Gary's agent sees no mailbox tools work for Gwen's question.
        Passport::actingAs($this->f->otherGuest, [Scopes::MCP_USE, 'claims:write']);
        $this->tool('claim_genai_request', ['queue' => DuplicateCheck::QUEUE])->assertJsonPath('result.structuredContent.empty', true);

        // Gwen's agent claims it, answers, and the answer becomes a match.
        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'claims:write']);
        $this->assertContains('claim_genai_request', array_column((array) $this->mcp('tools/list')->json('result.tools'), 'name'));
        $claim = $this->tool('claim_genai_request', ['queue' => DuplicateCheck::QUEUE])->json('result.structuredContent.request');
        $this->assertIsArray($claim);
        $this->assertStringContainsString('Blue scarf', (string) json_encode($claim['input']));
        $this->tool('complete_genai_request', [
            'request_id' => $claim['id'],
            'lease_token' => $claim['lease_token'],
            'response' => ['text' => '', 'tool_calls' => [['name' => 'report_matches', 'input' => ['matches' => [['gift_id' => $this->f->gift->id, 'reason' => 'Same scarf.']]]]]],
            'executor' => ['client' => 'test'],
        ])->assertJsonPath('result.isError', false);
        $this->assertSame(0, $this->withoutMockingConsoleOutput()->artisan('genai:mcp:deliver'));

        $this->assertSame('Same scarf.', GiftMatch::query()->where('item_id', $item->id)->sole()->reason);

        // A connection without claims:write gets no mailbox tools.
        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'lists:read']);
        $this->assertNotContains('claim_genai_request', array_column((array) $this->mcp('tools/list')->json('result.tools'), 'name'));
    }

    public function test_an_answer_about_an_older_description_is_dropped(): void
    {
        FakeModel::answers([], deploymentKey: false);
        config(['genai.mcp.enabled' => true]);
        $item = $this->addItem('Blue scarf');
        $asked = McpRequest::query()->sole();
        $this->assertSame(DuplicateCheck::fingerprint($item), $asked->metadata['wishlist_item_fingerprint'] ?? null);

        // The owner renames it while the question waits; the edit asks again.
        app(UpdateItem::class)->handle($this->f->owner, $item, ['name' => 'Garden hose']);
        $this->assertSame(2, McpRequest::query()->count());

        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'claims:write']);
        // Both questions are claimable; answer the one about the scarf.
        $claims = [];
        foreach ([1, 2] as $attempt) {
            $claimed = $this->tool('claim_genai_request', ['queue' => DuplicateCheck::QUEUE])->json('result.structuredContent.request');
            $this->assertIsArray($claimed);
            $claims[$claimed['id']] = $claimed;
        }
        $claim = $claims[$asked->id] ?? null;
        $this->assertIsArray($claim);
        $this->tool('complete_genai_request', [
            'request_id' => $claim['id'],
            'lease_token' => $claim['lease_token'],
            'response' => ['text' => '', 'tool_calls' => [['name' => 'report_matches', 'input' => ['matches' => [['gift_id' => $this->f->gift->id, 'reason' => 'Same scarf.']]]]]],
            'executor' => ['client' => 'test'],
        ])->assertJsonPath('result.isError', false);
        $this->assertSame(0, $this->withoutMockingConsoleOutput()->artisan('genai:mcp:deliver'));

        $this->assertSame(0, GiftMatch::query()->where('item_id', $item->id)->count(), 'The answer was about a scarf; the item is a hose now.');
    }

    public function test_an_unreadable_personal_key_falls_through_to_the_mailbox(): void
    {
        FakeModel::answers([], deploymentKey: false);
        config(['genai.mcp.enabled' => true]);
        UserAiKey::query()->create(['user_id' => $this->f->guest->id, 'provider' => 'anthropic', 'api_key' => 'sk-gwens-own-key']);
        // As after an APP_KEY rotation: the stored ciphertext no longer decrypts.
        DB::table('user_ai_keys')->where('user_id', $this->f->guest->id)->update(['api_key' => 'not-a-ciphertext']);

        $this->addItem('Blue scarf');

        $this->assertSame([], FakeModel::requests());
        $this->assertSame([(string) $this->f->guest->id], McpRequest::query()->get()->map(fn (McpRequest $request): string => (string) ($request->metadata['wishlist_user_id'] ?? ''))->all());
    }

    public function test_every_one_of_a_givers_gifts_is_checked_in_batches(): void
    {
        foreach (range(1, DuplicateCheck::BATCH + 10) as $n) {
            Gift::query()->create(['list_id' => $this->f->list->id, 'user_id' => $this->f->guest->id, 'name' => 'Gift '.$n]);
        }
        $newest = Gift::query()->create(['list_id' => $this->f->list->id, 'user_id' => $this->f->guest->id, 'name' => 'The newest gift']);
        FakeModel::answers([['gift_id' => $newest->id, 'reason' => 'Same.']]);

        $item = $this->addItem('The newest gift');

        $bodies = array_map(static fn ($request): string => $request->body(), FakeModel::requests());
        $this->assertCount(2, $bodies, 'One giver, '.(DuplicateCheck::BATCH + 12).' gifts: two questions.');
        $this->assertSame(1, count(array_filter($bodies, fn (string $body): bool => str_contains($body, $newest->id))));
        $this->assertSame($newest->id, GiftMatch::query()->where('item_id', $item->id)->sole()->gift_id);
    }

    public function test_a_queued_question_is_refused_once_the_giver_leaves_the_list(): void
    {
        FakeModel::answers([], deploymentKey: false);
        config(['genai.mcp.enabled' => true]);
        $this->addItem('Blue scarf');
        $this->assertSame(1, McpRequest::query()->count());

        app(RemoveMember::class)->handle($this->f->owner, $this->f->guestMember);

        Passport::actingAs($this->f->guest, [Scopes::MCP_USE, 'claims:write']);
        $this->tool('claim_genai_request', ['queue' => DuplicateCheck::QUEUE])->assertJsonPath('result.structuredContent.empty', true);
    }

    public function test_ai_key_over_rest_is_stored_encrypted_and_never_returned(): void
    {
        Passport::actingAs($this->f->guest, ['claims:write']);

        $this->withToken('test-token')->getJson('/api/v1/me/ai-key')->assertOk()->assertJsonPath('data.configured', false);
        $this->putJson('/api/v1/me/ai-key', ['provider' => 'anthropic', 'api_key' => 'sk-ant-secret-1234', 'model' => 'claude-opus-5-5'])
            ->assertOk()->assertJsonPath('data.key_ends_with', '1234')->assertJsonMissingPath('data.api_key');
        $this->assertStringNotContainsString('sk-ant-secret', (string) DB::table('user_ai_keys')->value('api_key'));
        $this->putJson('/api/v1/me/ai-key', ['provider' => 'openai', 'api_key' => 'sk-whatever'])->assertStatus(422);
        $this->deleteJson('/api/v1/me/ai-key')->assertOk()->assertJsonPath('data.configured', false);
        $this->assertSame(0, UserAiKey::query()->count());
    }

    private function addItem(string $name): Item
    {
        $id = app(CreateItem::class)->handle($this->f->owner, $this->f->list, ['name' => $name])['id'];

        return Item::query()->whereKey((string) $id)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return TestResponse<Response>
     */
    private function tool(string $name, array $arguments = []): TestResponse
    {
        return $this->mcp('tools/call', ['name' => $name, 'arguments' => (object) $arguments])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    private function mcp(string $method, array $params = []): TestResponse
    {
        $initialize = $this->withToken('test-token')->postJson('/api/v1/mcp', [
            'jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Wishlist tests', 'version' => '1']],
        ])->assertOk();
        $headers = ['Mcp-Protocol-Version' => '2025-06-18'];
        $session = $initialize->headers->get('Mcp-Session-Id');
        if (is_string($session) && $session !== '') {
            $headers['Mcp-Session-Id'] = $session;
        }

        return $this->withToken('test-token')->postJson('/api/v1/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, ...($params === [] ? [] : ['params' => $params])], $headers);
    }
}
