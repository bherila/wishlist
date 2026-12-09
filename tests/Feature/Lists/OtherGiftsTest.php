<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\AddGift;
use App\Domain\Lists\Actions\RemoveGift;
use App\Domain\Lists\Actions\UpdateGift;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Models\Gift;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

/** gifts.*: what guests got the owner off the list. Every guest sees them; only the giver changes them; owners never see them. */
final class OtherGiftsTest extends TestCase
{
    use RefreshDatabase;

    private CensusFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = CensusFixture::seed();
    }

    public function test_a_guest_records_a_gift_and_every_guest_sees_it_but_no_owner(): void
    {
        $gift = app(AddGift::class)->handle($this->f->otherGuest, $this->f->list, ['name' => 'Rain boots', 'notes' => 'Size 7']);
        $this->assertSame(['Rain boots', 'Gary Guest', true], [$gift['name'], $gift['user']['name'], $gift['mine']]);

        $gwen = Projections::for(ListViewer::for($this->f->guest, $this->f->list))->list();
        $this->assertSame([CensusFixture::GIFT_SENTINEL.' scarf', 'Rain boots'], array_column($gwen['gifts'], 'name'));
        $this->assertSame([true, false], array_column($gwen['gifts'], 'mine'));

        $owner = Projections::for(ListViewer::for($this->f->owner, $this->f->list))->list();
        $this->assertArrayNotHasKey('gifts', $owner);
        $this->assertStringNotContainsString('Rain boots', (string) json_encode($owner));
    }

    public function test_only_the_giver_edits_or_removes_and_input_is_checked(): void
    {
        $this->assertThrows(fn () => app(UpdateGift::class)->handle($this->f->otherGuest, $this->f->gift, ['name' => 'Mine now']), AuthorizationException::class);
        $this->assertThrows(fn () => app(RemoveGift::class)->handle($this->f->otherGuest, $this->f->gift), AuthorizationException::class);
        $this->assertThrows(fn () => app(AddGift::class)->handle($this->f->guest, $this->f->list, ['name' => '']), ValidationException::class);
        try {
            app(AddGift::class)->handle($this->f->outsider, $this->f->list, ['name' => 'Hi']);
            $this->fail('A stranger recorded a gift.');
        } catch (NotFoundHttpException|ModelNotFoundException) {
            $this->assertSame(1, Gift::query()->count(), 'A stranger gets 404, as for the list itself.');
        }

        $this->assertSame('Navy', app(UpdateGift::class)->handle($this->f->guest, $this->f->gift, ['notes' => 'Navy'])['notes']);
        $this->assertSame(['id' => $this->f->gift->id, 'removed' => true], app(RemoveGift::class)->handle($this->f->guest, $this->f->gift));
        $this->assertSame(0, Gift::query()->count());
    }

    public function test_gifts_over_rest(): void
    {
        Passport::actingAs($this->f->otherGuest, ['claims:write', 'lists:read']);
        $created = $this->withToken('test-token')->postJson('/api/v1/lists/'.$this->f->list->id.'/gifts', ['name' => 'Rain boots'])->assertCreated();
        $this->putJson('/api/v1/gifts/'.$created->json('data.id'), ['name' => 'Red rain boots'])->assertOk()->assertJsonPath('data.name', 'Red rain boots');
        $this->getJson('/api/v1/lists/'.$this->f->list->id)->assertOk()->assertJsonPath('data.gifts.1.name', 'Red rain boots');
        $this->deleteJson('/api/v1/gifts/'.$this->f->gift->id)->assertForbidden();

        Passport::actingAs($this->f->owner, ['claims:write', 'lists:read']);
        $this->postJson('/api/v1/lists/'.$this->f->list->id.'/gifts', ['name' => 'Hi'])->assertForbidden();
        $this->getJson('/api/v1/lists/'.$this->f->list->id)->assertOk()->assertJsonMissingPath('data.gifts');
    }
}
