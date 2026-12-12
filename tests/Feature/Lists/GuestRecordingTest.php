<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\AddGift;
use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\ReleaseClaim;
use App\Domain\Lists\Actions\RemoveGift;
use App\Domain\Lists\Actions\UpdateGift;
use App\Domain\Lists\MemberRole;
use App\Jobs\NotifyRecordedGuest;
use App\Mail\GuestRecordingMail;
use App\Models\Gift;
use App\Models\ListMember;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

final class GuestRecordingTest extends TestCase
{
    use RefreshDatabase;

    private CensusFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = CensusFixture::seed();
        Mail::fake();
    }

    /** @return array{on_behalf_of: int, recording_note: string} */
    private function input(): array
    {
        return ['on_behalf_of' => $this->f->guestMember->id, 'recording_note' => 'Confirmed by text'];
    }

    private function asGuest(User $guest): void
    {
        Passport::actingAs($guest, ['claims:write', 'lists:read']);
        $this->withToken('test-token');
    }

    public function test_claim_reserves_immediately_and_only_the_buyer_can_confirm_or_correct(): void
    {
        $f = $this->f;
        $path = '/api/v1/items/'.$f->partialItem->id;
        $this->asGuest($f->otherGuest);
        $this->postJson($path.'/claim-on-behalf', [...$this->input(), 'quantity' => 6])->assertUnprocessable();
        $response = $this->postJson($path.'/claim-on-behalf', [...$this->input(), 'quantity' => 2, 'done' => true])
            ->assertOk()->assertJsonPath('data.available', 3)->assertJsonPath('data.my_claim_quantity', 3)
            ->assertJsonPath('data.claims.1.user.id', $f->guest->id)
            ->assertJsonPath('data.claims.1.done', true)->assertJsonPath('data.claims.1.recording.can_withdraw', true);
        $withdraw = ['recording' => $response->json('data.claims.1.recording.id')];
        $this->postJson($path.'/claim-on-behalf', $this->input())->assertUnprocessable();
        Mail::assertQueued(GuestRecordingMail::class, fn (GuestRecordingMail $mail) => $mail->hasTo($f->guest->email) && str_contains($mail->render(), '#claim-'.$f->partialItem->id));
        Mail::assertQueuedCount(1);

        $this->asGuest($f->guest);
        $this->putJson($path.'/claim', ['confirm' => true])->assertOk()
            ->assertJsonPath('data.my_claim_quantity', 2)->assertJsonPath('data.claims.1.recording.confirmed', true)
            ->assertJsonPath('data.claims.1.recording.note', 'Confirmed by text');
        $this->asGuest($f->otherGuest);
        $this->postJson($path.'/withdraw-recording', $withdraw)->assertForbidden();
        $this->asGuest($f->guest);
        $this->postJson($path.'/claim', ['quantity' => 1])->assertOk()->assertJsonPath('data.available', 4);
        $this->deleteJson($path.'/claim')->assertOk()->assertJsonPath('data.available', 5);
    }

    public function test_withdrawal_is_bound_to_the_original_claim_and_cannot_replace_a_self_claim(): void
    {
        $f = $this->f;
        $claim = app(ClaimItem::class);
        $result = $claim->handle($f->otherGuest, $f->plainItem, 1, $this->input());
        $id = (int) $result['claims'][0]['recording']['id'];
        $this->assertSame(1, app(ReleaseClaim::class)->handle($f->otherGuest, $f->plainItem, $id)['available']);
        $claim->handle($f->guest, $f->plainItem);
        $this->assertSame(0, app(ReleaseClaim::class)->handle($f->otherGuest, $f->plainItem, $id)['available']);
        $this->assertThrows(fn () => $claim->handle($f->otherGuest, $f->plainItem, 1, $this->input()), ValidationException::class);
    }

    public function test_only_joined_other_guests_on_this_list_are_valid(): void
    {
        $f = $this->f;
        $this->asGuest($f->otherGuest);
        $foreign = ListMember::factory()->forUser($f->outsider)->create();
        $ids = [];
        foreach ([$f->owner, $f->otherGuest] as $user) {
            $ids[] = $f->list->activeMembers()->where('user_id', $user->id)->sole()->id;
        }
        foreach ([...$ids, $foreign->id, $f->pendingMember->id, 999999] as $id) {
            $this->postJson('/api/v1/items/'.$f->plainItem->id.'/claim-on-behalf', ['on_behalf_of' => $id])->assertUnprocessable();
            $this->postJson('/api/v1/lists/'.$f->list->id.'/gifts', ['name' => 'Book', 'on_behalf_of' => $id])->assertUnprocessable();
        }
        Mail::assertNothingQueued();
        $this->assertSame(0, $f->plainItem->claims()->count());
    }

    public function test_giver_adopts_edits_and_links_a_recorded_gift_as_their_own_done_claim(): void
    {
        $f = $this->f;
        $this->asGuest($f->otherGuest);
        $created = $this->postJson('/api/v1/lists/'.$f->list->id.'/gifts', ['name' => 'Vase', ...$this->input()])
            ->assertCreated()->assertJsonPath('data.mine', false)->assertJsonPath('data.user.id', $f->guest->id)
            ->assertJsonPath('data.recording.can_withdraw', true);
        $path = '/api/v1/gifts/'.$created->json('data.id');
        Mail::assertQueued(GuestRecordingMail::class, fn (GuestRecordingMail $mail) => $mail->hasTo($f->guest->email));
        $this->putJson($path, ['name' => 'Wrong'])->assertForbidden();
        $this->postJson($path.'/link', ['item' => $f->plainItem->id])->assertForbidden();

        $this->asGuest($f->guest);
        $this->putJson($path, ['confirm' => true])->assertOk()->assertJsonPath('data.recording.confirmed', true);
        $this->putJson($path, ['name' => 'Blue vase'])->assertOk();
        $this->asGuest($f->otherGuest);
        $this->deleteJson($path)->assertForbidden();
        $this->asGuest($f->guest);
        $this->postJson($path.'/link', ['item' => $f->plainItem->id])->assertOk()
            ->assertJsonPath('data.my_claim_done', true)->assertJsonPath('data.claims.0.recording.confirmed', true);
        $this->assertSame($f->guest->id, $f->plainItem->claims()->sole()->user_id);
    }

    public function test_unrelated_guest_sees_the_giver_without_the_recording_history(): void
    {
        $f = $this->f;
        ListMember::factory()->forUser($f->outsider)->guest()->create(['list_id' => $f->list->id]);
        app(AddGift::class)->handle($f->otherGuest, $f->list, ['name' => 'New gift', ...$this->input()]);
        app(ClaimItem::class)->handle($f->otherGuest, $f->plainItem, 1, $this->input());
        $this->asGuest($f->outsider);
        $this->getJson('/api/v1/lists/'.$f->list->id)->assertOk()
            ->assertJsonPath('data.gifts.1.user.id', $f->guest->id)
            ->assertJsonPath('data.items.2.claims.0.user.id', $f->guest->id)
            ->assertJsonMissingPath('data.gifts.1.recording')
            ->assertJsonMissingPath('data.items.2.claims.0.recording')
            ->assertDontSee('Confirmed by text');
    }

    public function test_edit_confirms_a_gift_and_delayed_notifications_skip_owners(): void
    {
        $f = $this->f;
        $create = fn () => Gift::query()->findOrFail((string) app(AddGift::class)->handle($f->otherGuest, $f->list, ['name' => 'Book', ...$this->input()])['id']);
        $gift = $create();
        app(RemoveGift::class)->handle($f->otherGuest, $gift);
        $this->assertModelMissing($gift);
        $gift = $create();
        app(UpdateGift::class)->handle($f->guest, $gift, ['notes' => 'Blue']);
        $this->assertThrows(fn () => app(RemoveGift::class)->handle($f->otherGuest, $gift), AuthorizationException::class);
        app(RemoveGift::class)->handle($f->guest, $gift);

        $pending = $create();
        Mail::fake();
        $f->guestMember->update(['role' => MemberRole::Owner]);
        NotifyRecordedGuest::dispatchSync(null, $pending->id);
        Mail::assertNothingQueued();
    }
}
