<?php

namespace Tests\Feature\Domain;

use App\Domain\Lists\Actions\ArchiveList;
use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\CreateItem;
use App\Domain\Lists\Actions\DeleteItem;
use App\Domain\Lists\Actions\ListMessages;
use App\Domain\Lists\Actions\ReorderItems;
use App\Domain\Lists\Actions\SuggestItemDetails;
use App\Domain\Lists\Actions\UpdateItem;
use App\Domain\Lists\Events\ItemAdded;
use App\Domain\Lists\Events\ItemChangedAfterClaim;
use App\Domain\Lists\Events\MessagePosted;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageSource;
use App\Models\Item;
use App\Models\ItemMessage;
use App\Models\ListEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

final class ItemActionsTest extends DomainTestCase
{
    public function test_an_owner_adds_items_in_order(): void
    {
        Event::fake([ItemAdded::class]);

        $first = app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Kettle', 'price_estimate_cents' => 4500, 'quantity' => 2]);
        $second = app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Mugs']);

        $this->assertSame(['Kettle', 2, 'USD'], [$first['name'], $first['quantity'], $first['currency']]);
        $this->assertGreaterThan($first['position'], $second['position']);
        $this->assertArrayNotHasKey('claims', $first);
        Event::assertDispatchedTimes(ItemAdded::class, 2);
    }

    public function test_item_input_is_validated(): void
    {
        foreach ([['name' => ''], ['name' => 'x', 'quantity' => 0], ['name' => 'x', 'price_estimate_cents' => -1], ['name' => 'x', 'url' => 'javascript:alert(1)'], ['name' => str_repeat('n', 201)]] as $input) {
            try {
                app(CreateItem::class)->handle($this->owner, $this->list, $input);
                $this->fail('Accepted '.json_encode($input));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_owner_sets_replaces_and_clears_details(): void
    {
        Event::fake([ItemAdded::class]);

        $created = app(CreateItem::class)->handle($this->owner, $this->list, [
            'name' => 'Rain jacket',
            'specs' => [['name' => ' Size ', 'value' => ' M '], ['name' => 'Colour', 'value' => 'Navy']],
        ]);
        $this->assertSame([['name' => 'Size', 'value' => 'M', 'flexible' => false], ['name' => 'Colour', 'value' => 'Navy', 'flexible' => false]], $created['specs']);

        $item = Item::query()->findOrFail((string) $created['id']);
        $updated = app(UpdateItem::class)->handle($this->owner, $item, ['specs' => [['name' => 'Colour', 'value' => 'Olive', 'flexible' => true]]]);
        $this->assertSame([['name' => 'Colour', 'value' => 'Olive', 'flexible' => true]], $updated['specs']);
        $this->assertSame(['specs'], ListEvent::query()->where('item_id', $item->id)->latest('id')->firstOrFail()->data['fields'] ?? null);

        $cleared = app(UpdateItem::class)->handle($this->owner, $item->refresh(), ['specs' => []]);
        $this->assertSame([], $cleared['specs']);
        $this->assertNull($item->refresh()->specs);

        $plain = app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Mugs']);
        $this->assertSame([], $plain['specs']);
    }

    public function test_details_are_validated(): void
    {
        $spec = fn (string $name, string $value = 'x'): array => ['name' => $name, 'value' => $value];
        foreach ([
            'not a list' => ['size' => 'M'],
            'too many' => array_map(fn (int $i): array => $spec('Detail '.$i), range(1, 13)),
            'blank name' => [$spec('   ')],
            'blank value' => [$spec('Size', '  ')],
            'long name' => [$spec(str_repeat('n', 41))],
            'long value' => [$spec('Size', str_repeat('v', 201))],
            'duplicate name' => [$spec('Size'), $spec('size')],
            'extra key' => [['name' => 'Size', 'value' => 'M', 'price' => 1]],
            'flexible not boolean' => [['name' => 'Size', 'value' => 'M', 'flexible' => 'maybe']],
            'not an object' => ['Size: M'],
        ] as $case => $specs) {
            try {
                app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'x', 'specs' => $specs]);
                $this->fail('Accepted '.$case);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_owner_sets_replaces_and_clears_other_options(): void
    {
        Event::fake([ItemAdded::class]);

        $created = app(CreateItem::class)->handle($this->owner, $this->list, [
            'name' => 'Ski boot dryer',
            'url' => 'https://www.amazon.com/dp/B00SNOWPEA',
            'options' => [
                ['name' => ' DryGuy Force Dry ', 'url' => ' https://www.scheels.com/p/force-dry ', 'price_estimate_cents' => 4999],
                ['name' => 'Dryguy 4-port', 'url' => '', 'notes' => ' used, good condition '],
            ],
        ]);
        $this->assertSame([
            ['name' => 'DryGuy Force Dry', 'url' => 'https://www.scheels.com/p/force-dry', 'price_estimate_cents' => 4999, 'notes' => null],
            ['name' => 'Dryguy 4-port', 'url' => null, 'price_estimate_cents' => null, 'notes' => 'used, good condition'],
        ], $created['options']);

        $item = Item::query()->findOrFail((string) $created['id']);
        $updated = app(UpdateItem::class)->handle($this->owner, $item, ['options' => [['name' => 'DryGuy Travel Dry DX', 'url' => null, 'price_estimate_cents' => null, 'notes' => null]]]);
        $this->assertSame([['name' => 'DryGuy Travel Dry DX', 'url' => null, 'price_estimate_cents' => null, 'notes' => null]], $updated['options']);
        $this->assertSame(['options'], ListEvent::query()->where('item_id', $item->id)->latest('id')->firstOrFail()->data['fields'] ?? null);

        $cleared = app(UpdateItem::class)->handle($this->owner, $item->refresh(), ['options' => null]);
        $this->assertSame([], $cleared['options']);
        $this->assertNull($item->refresh()->options);

        $plain = app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Mugs']);
        $this->assertSame([], $plain['options']);
    }

    public function test_other_options_are_validated(): void
    {
        $option = fn (array $extra = []): array => ['name' => 'DryGuy Force Dry'] + $extra;
        foreach ([
            'not a list' => ['name' => 'DryGuy'],
            'too many' => array_map(fn (int $i): array => $option(), range(1, 11)),
            'blank name' => [['name' => '   ']],
            'no name' => [['url' => 'https://example.com']],
            'long name' => [['name' => str_repeat('n', 201)]],
            'unsafe link' => [$option(['url' => 'javascript:alert(1)'])],
            'negative price' => [$option(['price_estimate_cents' => -1])],
            'long notes' => [$option(['notes' => str_repeat('n', 301)])],
            'extra key' => [$option(['shop' => 'Scheels'])],
            'not an object' => ['DryGuy Force Dry'],
        ] as $case => $options) {
            try {
                app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'x', 'options' => $options]);
                $this->fail('Accepted '.$case);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_priority_and_substitutes_default_change_and_are_validated(): void
    {
        Event::fake([ItemAdded::class]);

        $plain = app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Mugs']);
        $this->assertSame(['normal', null], [$plain['priority'], $plain['substitutes']]);

        $item = Item::query()->findOrFail((string) $plain['id']);
        $updated = app(UpdateItem::class)->handle($this->owner, $item, ['priority' => 'high', 'substitutes' => 'exact_only']);
        $this->assertSame(['high', 'exact_only'], [$updated['priority'], $updated['substitutes']]);

        $cleared = app(UpdateItem::class)->handle($this->owner, $item->refresh(), ['substitutes' => null]);
        $this->assertNull($cleared['substitutes']);

        foreach ([['priority' => 'urgent'], ['priority' => null], ['substitutes' => 'maybe']] as $input) {
            try {
                app(UpdateItem::class)->handle($this->owner, $item->refresh(), $input);
                $this->fail('Accepted '.json_encode($input));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_detail_suggestions_come_from_lists_the_actor_owns_only(): void
    {
        Item::factory()->create(['list_id' => $this->list->id, 'specs' => [['name' => 'Size', 'value' => 'M'], ['name' => 'Colour', 'value' => 'Navy']]]);
        $this->travel(1)->minutes();
        Item::factory()->create(['list_id' => $this->list->id, 'specs' => [['name' => 'size', 'value' => 'L'], ['name' => 'Size2', 'value' => 'x']]]);
        $this->travel(1)->minutes();
        Item::factory()->create(['list_id' => $this->list->id, 'specs' => [['name' => 'Size', 'value' => 'm']]]);

        $suggestions = app(SuggestItemDetails::class)->handle($this->owner);

        $this->assertSame([
            ['name' => 'Size', 'values' => ['m', 'L']],
            ['name' => 'Size2', 'values' => ['x']],
            ['name' => 'Colour', 'values' => ['Navy']],
        ], $suggestions);
        // A guest on the list, and a stranger, get nothing from it.
        $this->assertSame([], app(SuggestItemDetails::class)->handle($this->guest));
        $this->assertSame([], app(SuggestItemDetails::class)->handle($this->stranger));
    }

    public function test_a_guest_cannot_add_edit_delete_or_reorder(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id]);
        foreach ([
            fn () => app(CreateItem::class)->handle($this->guest, $this->list, ['name' => 'x']),
            fn () => app(UpdateItem::class)->handle($this->guest, $item, ['name' => 'x']),
            fn () => app(DeleteItem::class)->handle($this->guest, $item),
            fn () => app(ReorderItems::class)->handle($this->guest, $this->list, ['item_ids' => [$item->id]]),
        ] as $call) {
            try {
                $call();
                $this->fail('A guest changed an item.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_stranger_gets_not_found(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id]);

        $this->expectException(ModelNotFoundException::class);
        app(UpdateItem::class)->handle($this->stranger, $item, ['name' => 'x']);
    }

    public function test_editing_a_claimed_item_tells_claimers_in_the_guests_lane_only(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id]);
        app(ClaimItem::class)->handle($this->guest, $item);
        Event::fake([ItemChangedAfterClaim::class, MessagePosted::class]);

        $asOwner = app(UpdateItem::class)->handle($this->owner, $item, ['name' => 'Blue kettle']);

        $notice = ItemMessage::query()->sole();
        $this->assertSame(MessageAudience::Guests, $notice->audience);
        $this->assertSame(MessageSource::System, $notice->source);
        $this->assertNull($notice->author_id);
        $this->assertStringContainsString('Olive Owner changed this item', $notice->body);
        $this->assertSame(0, $asOwner['question_count']);
        $this->assertSame([], app(ListMessages::class)->handle($this->owner, $item)['messages']);
        $this->assertCount(1, app(ListMessages::class)->handle($this->guest, $item)['messages']);
        Event::assertDispatched(ItemChangedAfterClaim::class, fn (ItemChangedAfterClaim $e) => $e->change === 'updated' && $e->claimerIds === [$this->guest->id]);
        Event::assertDispatched(MessagePosted::class);
        $this->assertTrue(ListEvent::query()->where('type', 'item_edited')->exists());
    }

    public function test_editing_an_unclaimed_item_posts_nothing_and_a_no_op_edit_records_nothing(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id, 'name' => 'Same']);

        app(UpdateItem::class)->handle($this->owner, $item, ['name' => 'Same']);
        app(UpdateItem::class)->handle($this->owner, $item, ['name' => 'Different']);

        $this->assertSame(0, ItemMessage::query()->count());
        $this->assertSame(1, ListEvent::query()->where('type', 'item_edited')->count());
    }

    public function test_deleting_a_claimed_item_soft_deletes_and_tells_claimers(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id]);
        app(ClaimItem::class)->handle($this->guest, $item);

        $this->assertSame(['id' => $item->id, 'deleted' => true], app(DeleteItem::class)->handle($this->owner, $item));

        $this->assertSoftDeleted($item);
        $this->assertStringContainsString('removed this item', ItemMessage::query()->sole()->body);
        $this->expectException(ModelNotFoundException::class);
        app(ListMessages::class)->handle($this->guest, $item->fresh() ?? $item);
    }

    public function test_reorder_needs_every_item_exactly_once(): void
    {
        $a = Item::factory()->create(['list_id' => $this->list->id, 'position' => 1]);
        $b = Item::factory()->create(['list_id' => $this->list->id, 'position' => 2]);

        $result = app(ReorderItems::class)->handle($this->owner, $this->list, ['item_ids' => [$b->id, $a->id]]);
        $this->assertSame([$b->id, $a->id], array_column($result['items'], 'id'));

        $this->expectException(ValidationException::class);
        app(ReorderItems::class)->handle($this->owner, $this->list, ['item_ids' => [$a->id]]);
    }

    public function test_an_archived_list_refuses_every_item_change(): void
    {
        $a = Item::factory()->create(['list_id' => $this->list->id, 'position' => 1, 'name' => 'Kept']);
        $b = Item::factory()->create(['list_id' => $this->list->id, 'position' => 2]);
        app(ArchiveList::class)->handle($this->owner, $this->list);
        $list = $this->list->fresh() ?? $this->list;
        $a = $a->fresh() ?? $a;

        foreach ([
            'create' => fn () => app(CreateItem::class)->handle($this->owner, $list, ['name' => 'Late']),
            'update' => fn () => app(UpdateItem::class)->handle($this->owner, $a, ['name' => 'Changed']),
            'delete' => fn () => app(DeleteItem::class)->handle($this->owner, $a),
            'reorder' => fn () => app(ReorderItems::class)->handle($this->owner, $list, ['item_ids' => [$b->id, $a->id]]),
        ] as $operation => $call) {
            try {
                $call();
                $this->fail("An archived list accepted an item {$operation}.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('list', $e->errors(), $operation);
            }
        }

        $this->assertNotSoftDeleted($a);
        $this->assertSame(['Kept', 1], [$a->fresh()?->name, $a->fresh()?->position]);
        $this->assertSame(2, $b->fresh()?->position);
    }
}
