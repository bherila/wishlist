<?php

namespace Tests\Feature\Domain;

use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\ReleaseClaim;
use App\Domain\Lists\Actions\ShowList;
use App\Domain\Lists\Actions\UpdateItem;
use App\Domain\Lists\Events\ItemChangedAfterClaim;
use App\Domain\Lists\Events\ItemClaimed;
use App\Domain\Lists\Events\ItemReleased;
use App\Models\Claim;
use App\Models\Item;
use App\Models\ItemFollower;
use App\Models\ItemMessage;
use App\Models\ListEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

final class ClaimActionsTest extends DomainTestCase
{
    public function test_a_guest_claims_and_follows_the_item(): void
    {
        Event::fake([ItemClaimed::class]);
        $item = Item::factory()->create(['list_id' => $this->list->id, 'quantity' => 6]);

        $result = app(ClaimItem::class)->handle($this->guest, $item, 2);

        $this->assertSame([2, 4, 2], [$result['claimed_quantity'], $result['available'], $result['my_claim_quantity']]);
        $this->assertSame('Gwen Guest', $result['claims'][0]['user']['name']);
        $this->assertTrue($result['following']);
        $this->assertTrue(ItemFollower::query()->where('item_id', $item->id)->where('user_id', $this->guest->id)->exists());
        $this->assertTrue(ListEvent::query()->where('type', 'claimed')->exists());
        Event::assertDispatched(ItemClaimed::class, fn (ItemClaimed $e) => $e->claim->quantity === 2 && $e->previousQuantity === 0);
    }

    public function test_two_claims_for_the_last_unit_cannot_both_succeed(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id, 'quantity' => 2]);
        $rival = $this->addGuest('Rival');
        $third = $this->addGuest('Third');
        app(ClaimItem::class)->handle($third, $item, 1);

        $outcomes = [];
        foreach ([$this->guest, $rival] as $claimer) {
            try {
                app(ClaimItem::class)->handle($claimer, $item, 1);
                $outcomes[] = 'ok';
            } catch (ValidationException $e) {
                $outcomes[] = 'refused';
                $this->assertStringContainsString('Someone else is already getting this', $e->getMessage());
            }
        }

        $this->assertSame(['ok', 'refused'], $outcomes);
        $this->assertSame(2, (int) Claim::query()->where('item_id', $item->id)->sum('quantity'));
    }

    public function test_the_claim_check_reads_the_total_after_locking_the_item_row(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id, 'quantity' => 1]);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            // Identifier quoting differs by driver ("items" on SQLite, `items` on MariaDB).
            $queries[] = str_replace(['"', '`'], '', $query->sql);
        });

        app(ClaimItem::class)->handle($this->guest, $item);

        $lock = $this->firstIndex($queries, fn (string $sql) => str_starts_with($sql, 'select * from items') && str_contains($sql, 'id = ?'));
        $sum = $this->firstIndex($queries, fn (string $sql) => str_contains($sql, 'sum(quantity)'));
        $this->assertNotNull($lock);
        $this->assertNotNull($sum);
        $this->assertLessThan($sum, $lock, 'The total must be read after the item row is locked.');
        // On MySQL/MariaDB the lock is a real SELECT ... FOR UPDATE.
        $locking = Item::query()->whereKey($item->id)->lockForUpdate()->toBase();
        $this->assertStringContainsString('for update', (new MySqlGrammar(DB::connection()))->compileSelect($locking));
    }

    public function test_partial_claims_never_exceed_the_quantity(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id, 'quantity' => 8]);
        $rival = $this->addGuest();
        app(ClaimItem::class)->handle($rival, $item, 5);

        try {
            app(ClaimItem::class)->handle($this->guest, $item, 4);
            $this->fail('Over-claimed.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Only 3 still available', $e->getMessage());
        }

        $this->assertSame(0, app(ClaimItem::class)->handle($this->guest, $item, 3)['available']);
        // Lowering one's own claim is always allowed; raising it is held to what is left.
        $this->assertSame(1, app(ClaimItem::class)->handle($this->guest, $item, 2)['available']);
        $this->assertSame(1, Claim::query()->where('user_id', $this->guest->id)->count());
    }

    public function test_an_owner_cannot_claim_or_release(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id]);

        foreach ([fn () => app(ClaimItem::class)->handle($this->owner, $item), fn () => app(ReleaseClaim::class)->handle($this->owner, $item)] as $call) {
            try {
                $call();
                $this->fail('An owner reached a claim.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, Claim::query()->count());
    }

    public function test_a_stranger_gets_not_found(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id]);

        $this->expectException(ModelNotFoundException::class);
        app(ClaimItem::class)->handle($this->stranger, $item);
    }

    public function test_release_puts_it_back(): void
    {
        Event::fake([ItemReleased::class]);
        $item = Item::factory()->create(['list_id' => $this->list->id]);
        app(ClaimItem::class)->handle($this->guest, $item);

        $result = app(ReleaseClaim::class)->handle($this->guest, $item);

        $this->assertSame([0, 1], [$result['my_claim_quantity'], $result['available']]);
        $this->assertSame(0, Claim::query()->count());
        Event::assertDispatchedTimes(ItemReleased::class, 1);
        app(ReleaseClaim::class)->handle($this->guest, $item);
        Event::assertDispatchedTimes(ItemReleased::class, 1);
    }

    public function test_claims_and_releases_never_touch_item_or_list_timestamps(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id, 'quantity' => 3]);
        $itemStamp = $item->fresh()?->updated_at?->toJSON();
        $listStamp = $this->list->fresh()?->updated_at?->toJSON();
        $this->travel(10)->minutes();

        app(ClaimItem::class)->handle($this->guest, $item, 1);
        app(ClaimItem::class)->handle($this->guest, $item, 2);
        app(ReleaseClaim::class)->handle($this->guest, $item);

        $this->assertSame($itemStamp, $item->fresh()?->updated_at?->toJSON());
        $this->assertSame($listStamp, $this->list->fresh()?->updated_at?->toJSON());
    }

    /**
     * @param  list<string>  $queries
     * @param  callable(string): bool  $match
     */
    private function firstIndex(array $queries, callable $match): ?int
    {
        foreach ($queries as $i => $sql) {
            if ($match($sql)) {
                return $i;
            }
        }

        return null;
    }

    public function test_an_over_claimed_item_can_always_be_lowered_or_released_and_shows_none_available(): void
    {
        $item = Item::factory()->create(['list_id' => $this->list->id, 'quantity' => 3]);
        $rival = $this->addGuest('Rival');
        app(ClaimItem::class)->handle($this->guest, $item, 2);
        app(ClaimItem::class)->handle($rival, $item, 1);
        Event::fake([ItemChangedAfterClaim::class]);

        // The owner lowers the quantity below the 3 claimed.
        $asOwner = app(UpdateItem::class)->handle($this->owner, $item, ['quantity' => 1]);
        $this->assertSame(1, $asOwner['quantity']);
        $this->assertArrayNotHasKey('available', $asOwner);

        // Claimers hear about it in the guests lane, with the new numbers.
        $notice = ItemMessage::query()->where('item_id', $item->id)->sole();
        $this->assertSame('guests', $notice->audience->value);
        $this->assertStringContainsString('It now asks for 1, and 3 are claimed.', $notice->body);
        Event::assertDispatched(ItemChangedAfterClaim::class, fn (ItemChangedAfterClaim $e) => $e->claimerIds === [$this->guest->id, $rival->id]);

        // Availability is capped at 0, on the item and across the list.
        $view = app(ShowList::class)->handle($this->guest, $this->list);
        $this->assertSame([3, 0], [$view['items'][0]['claimed_quantity'], $view['items'][0]['available']]);
        $this->assertSame(0, $view['available_count']);

        // Raising is still refused; keeping or lowering one's own claim is allowed.
        try {
            app(ClaimItem::class)->handle($rival, $item, 2);
            $this->fail('Raised a claim on an over-claimed item.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(2, app(ClaimItem::class)->handle($this->guest, $item, 2)['my_claim_quantity']);
        $lowered = app(ClaimItem::class)->handle($this->guest, $item, 1);
        $this->assertSame([1, 2, 0], [$lowered['my_claim_quantity'], $lowered['claimed_quantity'], $lowered['available']]);
        $released = app(ReleaseClaim::class)->handle($rival, $item);
        $this->assertSame([1, 0], [$released['claimed_quantity'], $released['available']]);
    }
}
