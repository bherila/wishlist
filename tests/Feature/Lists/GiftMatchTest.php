<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\DismissGiftMatch;
use App\Domain\Lists\Actions\LinkGift;
use App\Domain\Lists\Actions\ProposeGiftMatch;
use App\Domain\Lists\GiftMatches;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MatchSource;
use App\Domain\Lists\Projections\Projections;
use App\Models\Claim;
use App\Models\Gift;
use App\Models\GiftMatch;
use App\Models\ListEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

/** gifts.matches.* and gifts.link: an item the owner added may be a gift a guest already got. */
final class GiftMatchTest extends TestCase
{
    use RefreshDatabase;

    private CensusFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = CensusFixture::seed();
    }

    public function test_every_guest_sees_a_pending_match_and_any_guest_can_propose_one(): void
    {
        $proposed = app(ProposeGiftMatch::class)->handle($this->f->otherGuest, $this->f->gift, ['item' => $this->f->partialItem->id, 'reason' => 'Both scarves?']);
        $this->assertSame(['guest', 'Both scarves?', false], [$proposed['source'], $proposed['reason'], $proposed['dismissed']]);

        $list = Projections::for(ListViewer::for($this->f->guest, $this->f->list))->list();
        $this->assertSame([$this->f->plainItem->id, $this->f->partialItem->id], array_column($list['gift_matches'], 'item_id'));
        $this->assertArrayNotHasKey('gift_matches', Projections::for(ListViewer::for($this->f->owner, $this->f->list))->list());

        // An item on another list is not on offer.
        $this->assertThrows(fn () => app(ProposeGiftMatch::class)->handle($this->f->guest, $this->f->gift, ['item' => 'missing']), ModelNotFoundException::class);
    }

    public function test_only_the_giver_dismisses_and_the_check_does_not_propose_it_again(): void
    {
        $this->assertThrows(fn () => app(DismissGiftMatch::class)->handle($this->f->otherGuest, $this->f->match), AuthorizationException::class);

        $this->assertTrue(app(DismissGiftMatch::class)->handle($this->f->guest, $this->f->match)['dismissed']);
        GiftMatches::propose($this->f->gift, $this->f->plainItem, MatchSource::Check, 'Again', null);
        $this->assertNotNull($this->f->match->refresh()->dismissed_at, 'The check never revives a dismissed match.');
        $this->assertSame([], Projections::for(ListViewer::for($this->f->guest, $this->f->list))->list()['gift_matches']);

        // A guest proposing it by hand brings it back.
        app(ProposeGiftMatch::class)->handle($this->f->otherGuest, $this->f->gift, ['item' => $this->f->plainItem->id]);
        $this->assertNull($this->f->match->refresh()->dismissed_at);
    }

    public function test_linking_turns_the_gift_into_the_givers_done_claim(): void
    {
        $this->assertThrows(fn () => app(LinkGift::class)->handle($this->f->otherGuest, $this->f->gift, ['item' => $this->f->plainItem->id]), AuthorizationException::class);

        $item = app(LinkGift::class)->handle($this->f->guest, $this->f->gift, ['item' => $this->f->plainItem->id]);

        $this->assertSame([1, true, 0], [$item['my_claim_quantity'], $item['my_claim_done'], $item['available']]);
        $this->assertSame(0, Gift::query()->count());
        $this->assertSame(0, GiftMatch::query()->count(), 'The gift\'s matches go with it.');
        $this->assertSame(1, ListEvent::query()->where('type', ListEventType::GiftLinked)->count());
        $other = Projections::for(ListViewer::for($this->f->otherGuest, $this->f->list))->item($this->f->plainItem->refresh());
        $this->assertTrue($other['claims'][0]['done']);
    }

    public function test_a_second_link_of_a_gift_already_linked_is_refused_and_claims_nothing(): void
    {
        // Two tabs: both hold the gift; the first link wins.
        $stale = Gift::query()->findOrFail($this->f->gift->id);
        app(LinkGift::class)->handle($this->f->guest, $this->f->gift, ['item' => $this->f->plainItem->id]);

        $this->assertThrows(fn () => app(LinkGift::class)->handle($this->f->guest, $stale, ['item' => $this->f->partialItem->id]), ModelNotFoundException::class);
        $this->assertSame(0, Claim::query()->where('item_id', $this->f->partialItem->id)->where('user_id', $this->f->guest->id)->count());
        $this->assertSame(1, ListEvent::query()->where('type', ListEventType::GiftLinked)->count());
    }

    public function test_linking_to_an_item_someone_else_already_has_is_refused_and_keeps_the_gift(): void
    {
        // Gary claimed 3 of the 8 place settings; the claimedItem (1 of 1) is Gwen's own, so use Gary's gift.
        $gift = Gift::query()->create(['list_id' => $this->f->list->id, 'user_id' => $this->f->otherGuest->id, 'name' => 'Teapot']);

        $this->assertThrows(fn () => app(LinkGift::class)->handle($this->f->otherGuest, $gift, ['item' => $this->f->claimedItem->id]), ValidationException::class);
        $this->assertTrue(Gift::query()->whereKey($gift->id)->exists());
        $this->assertSame(0, Claim::query()->where('item_id', $this->f->claimedItem->id)->where('user_id', $this->f->otherGuest->id)->count());
    }

    public function test_an_agent_proposes_and_the_giver_links_over_rest(): void
    {
        Passport::actingAs($this->f->otherGuest, ['claims:write']);
        $this->withToken('test-token')->postJson('/api/v1/gifts/'.$this->f->gift->id.'/matches', ['item' => $this->f->partialItem->id, 'reason' => 'Same thing'])
            ->assertCreated()->assertJsonPath('data.source', 'guest');

        Passport::actingAs($this->f->guest, ['claims:write']);
        $this->postJson('/api/v1/gift-matches/'.$this->f->match->id.'/dismiss')->assertOk()->assertJsonPath('data.dismissed', true);
        $this->postJson('/api/v1/gifts/'.$this->f->gift->id.'/link', ['item' => $this->f->plainItem->id])->assertOk()->assertJsonPath('data.my_claim_done', true);

        Passport::actingAs($this->f->owner, ['claims:write']);
        $this->postJson('/api/v1/gift-matches/'.$this->f->match->id.'/dismiss')->assertNotFound();
    }
}
