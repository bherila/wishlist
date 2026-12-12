<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\AddAlreadyHave;
use App\Domain\Lists\Actions\ArchiveList;
use App\Domain\Lists\Actions\RemoveAlreadyHave;
use App\Domain\Lists\Actions\UpdateAlreadyHave;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Domain\Lists\Validation\AlreadyHaveRules;
use App\Models\AlreadyHave;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

/** already_have.*: things the owners already have, shown to everyone on the list, never claimable. */
final class AlreadyHaveTest extends TestCase
{
    use RefreshDatabase;

    private CensusFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = CensusFixture::seed();
    }

    public function test_owners_keep_the_list_and_everyone_on_it_sees_it(): void
    {
        $added = app(AddAlreadyHave::class)->handle($this->f->coOwner, $this->f->list, ['name' => '  Waffle iron ', 'url' => 'https://example.test/waffle', 'notes' => '']);
        $this->assertSame(['Waffle iron', 'https://example.test/waffle', null], [$added['name'], $added['url'], $added['notes']]);

        $entry = AlreadyHave::query()->findOrFail((string) $added['id']);
        $updated = app(UpdateAlreadyHave::class)->handle($this->f->owner, $entry, ['notes' => 'The Belgian one', 'url' => null]);
        $this->assertSame(['Waffle iron', null, 'The Belgian one'], [$updated['name'], $updated['url'], $updated['notes']]);

        foreach ([$this->f->owner, $this->f->guest] as $viewer) {
            $list = Projections::for(ListViewer::for($viewer, $this->f->list))->list();
            $this->assertSame(['Census stand mixer', 'Waffle iron'], array_column($list['already_have'], 'name'));
            $this->assertNotContains('Waffle iron', array_column($list['items'], 'name'), 'Not an item: nothing to claim.');
        }

        $this->assertSame(['id' => $entry->id, 'removed' => true], app(RemoveAlreadyHave::class)->handle($this->f->owner, $entry));
        $this->assertFalse(AlreadyHave::query()->whereKey($entry->id)->exists());
    }

    public function test_only_owners_write_and_input_is_bounded(): void
    {
        $this->assertThrows(fn () => app(AddAlreadyHave::class)->handle($this->f->guest, $this->f->list, ['name' => 'Rain boots']), AuthorizationException::class);
        $this->assertThrows(fn () => app(UpdateAlreadyHave::class)->handle($this->f->guest, $this->f->alreadyHave, ['name' => 'X']), AuthorizationException::class);
        $this->assertThrows(fn () => app(RemoveAlreadyHave::class)->handle($this->f->guest, $this->f->alreadyHave), AuthorizationException::class);
        $this->assertThrows(fn () => app(AddAlreadyHave::class)->handle($this->f->outsider, $this->f->list, ['name' => 'X']), ModelNotFoundException::class);

        foreach ([['name' => ''], ['name' => str_repeat('x', 201)], ['name' => 'X', 'url' => 'javascript:alert(1)'], ['name' => 'X', 'notes' => str_repeat('x', 501)]] as $bad) {
            $this->assertThrows(fn () => app(AddAlreadyHave::class)->handle($this->f->owner, $this->f->list, $bad), ValidationException::class);
        }

        foreach (range(2, AlreadyHaveRules::MAX_PER_LIST) as $n) {
            AlreadyHave::query()->create(['list_id' => $this->f->list->id, 'name' => 'Thing '.$n]);
        }
        $this->assertThrows(fn () => app(AddAlreadyHave::class)->handle($this->f->owner, $this->f->list, ['name' => 'One too many']), ValidationException::class);
        $this->assertCount(AlreadyHaveRules::MAX_PER_LIST, Projections::for(ListViewer::for($this->f->guest, $this->f->list))->list()['already_have']);
    }

    public function test_an_archived_list_is_read_only(): void
    {
        app(ArchiveList::class)->handle($this->f->owner, $this->f->list);
        $this->f->fresh();

        $this->assertThrows(fn () => app(AddAlreadyHave::class)->handle($this->f->owner, $this->f->list, ['name' => 'Waffle iron']), ValidationException::class);
        $this->assertThrows(fn () => app(RemoveAlreadyHave::class)->handle($this->f->owner, $this->f->alreadyHave), ValidationException::class);
    }

    public function test_move_keeps_only_the_saved_fields_and_notifies_claimers(): void
    {
        $item = $this->f->claimedItem;
        $notes = str_repeat('é', AlreadyHaveRules::NOTES_MAX);
        $item->update(['notes' => $notes.'extra', 'priority' => 'high', 'price_estimate_cents' => 1234]);
        Passport::actingAs($this->f->coOwner, ['lists:write']);
        $this->withToken('test-token')->postJson('/api/v1/items/'.$item->id.'/move-to-already-have')
            ->assertOk()->assertJsonPath('data', null);

        $this->assertSoftDeleted($item);
        $entry = $this->f->list->alreadyHave()->where('name', $item->name)->sole();
        $this->assertSame([$item->url, $notes], [$entry->url, $entry->notes]);
        $this->assertTrue($item->messages()->where('audience', 'guests')->whereNull('author_id')
            ->where('body', $this->f->coOwner->name.' removed this item after you claimed it.')->exists());
    }

    public function test_full_already_have_leaves_item_and_messages_untouched(): void
    {
        foreach (range(2, AlreadyHaveRules::MAX_PER_LIST) as $n) {
            AlreadyHave::query()->create(['list_id' => $this->f->list->id, 'name' => 'Thing '.$n]);
        }
        $item = $this->f->claimedItem;
        $before = $item->messages()->count();
        Passport::actingAs($this->f->owner, ['lists:write']);
        $this->withToken('test-token')->postJson('/api/v1/items/'.$item->id.'/move-to-already-have')->assertUnprocessable();
        $this->assertNotSoftDeleted($item);
        $this->assertSame($before, $item->messages()->count());
        $this->assertSame(AlreadyHaveRules::MAX_PER_LIST, $this->f->list->alreadyHave()->count());
    }

    public function test_already_have_over_rest(): void
    {
        Passport::actingAs($this->f->owner, ['lists:read', 'lists:write']);
        $created = $this->withToken('test-token')->postJson('/api/v1/lists/'.$this->f->list->id.'/already-have', ['name' => 'Waffle iron'])->assertCreated();
        $this->putJson('/api/v1/already-have/'.$created->json('data.id'), ['name' => 'Belgian waffle iron'])->assertOk()->assertJsonPath('data.name', 'Belgian waffle iron');
        $this->getJson('/api/v1/lists/'.$this->f->list->id)->assertOk()->assertJsonPath('data.already_have.1.name', 'Belgian waffle iron');

        Passport::actingAs($this->f->guest, ['lists:read', 'lists:write']);
        $this->getJson('/api/v1/lists/'.$this->f->list->id)->assertOk()->assertJsonPath('data.already_have.0.name', 'Census stand mixer');
        $this->deleteJson('/api/v1/already-have/'.$this->f->alreadyHave->id)->assertForbidden();

        Passport::actingAs($this->f->owner, ['lists:read', 'lists:write']);
        $this->deleteJson('/api/v1/already-have/'.$this->f->alreadyHave->id)->assertOk()->assertJsonPath('data.removed', true);
    }
}
