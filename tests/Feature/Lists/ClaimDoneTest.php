<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\MarkClaimDone;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Models\ListEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

/** claims.update: a guest marks their own claim done; other guests see it, owners never do. */
final class ClaimDoneTest extends TestCase
{
    use RefreshDatabase;

    private CensusFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = CensusFixture::seed();
    }

    public function test_a_guest_marks_their_claim_done_and_other_guests_see_it(): void
    {
        $updatedAt = $this->f->claimedItem->updated_at->toJSON();

        $mine = app(MarkClaimDone::class)->handle($this->f->guest, $this->f->claimedItem, true);

        $this->assertTrue($mine['my_claim_done']);
        $this->assertTrue($mine['claims'][0]['done']);
        $theirs = Projections::for(ListViewer::for($this->f->otherGuest, $this->f->list))->item($this->f->claimedItem->refresh());
        $this->assertTrue($theirs['claims'][0]['done']);
        $this->assertFalse($theirs['my_claim_done']);
        $this->assertSame($updatedAt, $this->f->claimedItem->refresh()->updated_at->toJSON(), 'A claim write never touches the item.');

        // Again: nothing changes, nothing more is recorded. Then undo.
        app(MarkClaimDone::class)->handle($this->f->guest, $this->f->claimedItem, true);
        $this->assertSame(1, ListEvent::query()->where('type', ListEventType::ClaimDone)->count());
        $this->assertFalse(app(MarkClaimDone::class)->handle($this->f->guest, $this->f->claimedItem, false)['my_claim_done']);
        $this->assertSame(1, ListEvent::query()->where('type', ListEventType::ClaimUndone)->count());
    }

    public function test_only_a_guest_with_a_claim_marks_it_done(): void
    {
        $this->assertThrows(fn () => app(MarkClaimDone::class)->handle($this->f->owner, $this->f->claimedItem, true), AuthorizationException::class);
        $this->assertThrows(fn () => app(MarkClaimDone::class)->handle($this->f->guest, $this->f->plainItem, true), ValidationException::class);
    }

    public function test_owner_purchase_keeps_claims_private_and_tracks_handoff_separately(): void
    {
        $item = $this->f->claimedItem;
        $path = '/api/v1/items/'.$item->id;
        Passport::actingAs($this->f->guest, ['claims:write']);
        $this->withToken('test-token')->putJson($path.'/claim', ['reimbursed' => true])->assertUnprocessable();
        $this->putJson($path.'/claim', ['done' => true])->assertOk();

        Passport::actingAs($this->f->owner, ['lists:write']);
        $this->putJson($path, ['self_purchased' => true])->assertUnprocessable();
        $purchase = ['self_purchased' => true, 'amount_paid_cents' => 1205, 'purchase_notes' => 'In the hall'];
        $this->postJson('/api/v1/lists/'.$item->list_id.'/items', ['name' => 'Mug', ...$purchase])
            ->assertCreated()->assertJsonPath('data.self_purchased', true);
        $this->putJson($path, $purchase)->assertOk()->assertJsonMissingPath('data.claims')
            ->assertJsonMissingPath('data.my_claim_reimbursed')->assertJsonPath('data.amount_paid_cents', 1205);
        $this->assertTrue($item->messages()->where('audience', 'guests')->where('body', 'like', '%Do not buy another%')->exists());

        Passport::actingAs($this->f->guest, ['claims:write']);
        $this->putJson($path.'/claim', ['reimbursed' => true])->assertOk()
            ->assertJsonPath('data.my_claim_done', false)->assertJsonPath('data.my_claim_reimbursed', true)
            ->assertJsonPath('data.purchase_notes', 'In the hall')->assertJsonPath('data.available', 0);
        $this->putJson($path.'/claim', ['done' => true])->assertOk()
            ->assertJsonPath('data.my_claim_done', true)->assertJsonPath('data.my_claim_reimbursed', true);

        Passport::actingAs($this->f->owner, ['lists:write']);
        $this->putJson($path, ['self_purchased' => false])->assertOk()
            ->assertJsonPath('data.amount_paid_cents', null)->assertJsonPath('data.purchase_notes', null);
        $this->assertFalse($item->claims()->sole()->reimbursed);
    }

    public function test_claims_update_over_rest(): void
    {
        Passport::actingAs($this->f->guest, ['claims:write']);
        $path = '/api/v1/items/'.$this->f->claimedItem->id.'/claim';

        $this->withToken('test-token')->putJson($path, ['done' => true])->assertOk()->assertJsonPath('data.my_claim_done', true);
        $this->putJson($path, ['done' => 'yes'])->assertStatus(422);
        Passport::actingAs($this->f->owner, ['claims:write']);
        $this->putJson($path, ['done' => true])->assertForbidden();
    }
}
