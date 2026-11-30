<?php

namespace Tests\Feature\Domain;

use App\Domain\Lists\Actions\ListMessages;
use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\Actions\SetItemMuted;
use App\Domain\Lists\Events\MessagePosted;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageRecipients;
use App\Domain\Lists\MessageSource;
use App\Models\Item;
use App\Models\ItemFollower;
use App\Models\ItemMessage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

final class MessageActionsTest extends DomainTestCase
{
    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->item = Item::factory()->create(['list_id' => $this->list->id]);
    }

    public function test_a_guest_message_defaults_to_the_guests_lane(): void
    {
        Event::fake([MessagePosted::class]);

        $message = app(PostMessage::class)->handle($this->guest, $this->item, ['body' => '  Got it!  ']);

        $this->assertSame(['guests', 'Got it!', 'web', false, true], [$message['audience'], $message['body'], $message['source'], $message['via_email'], $message['mine']]);
        $this->assertTrue(ItemFollower::query()->where('user_id', $this->guest->id)->exists());
        Event::assertDispatched(MessagePosted::class);
    }

    public function test_an_owner_message_is_always_everyone(): void
    {
        $message = app(PostMessage::class)->handle($this->owner, $this->item, ['body' => 'Blue please', 'audience' => 'guests']);

        $this->assertSame('everyone', $message['audience']);
    }

    public function test_owners_list_only_the_everyone_lane_and_guests_list_both(): void
    {
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'secret']);
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'question', 'audience' => 'everyone']);
        app(PostMessage::class)->handle($this->owner, $this->item, ['body' => 'answer']);

        $this->assertSame(['question', 'answer'], array_column(app(ListMessages::class)->handle($this->owner, $this->item)['messages'], 'body'));
        $this->assertSame(['secret', 'question', 'answer'], array_column(app(ListMessages::class)->handle($this->guest, $this->item)['messages'], 'body'));
    }

    public function test_messages_are_validated_and_strangers_get_not_found(): void
    {
        foreach ([['body' => '   '], ['body' => str_repeat('x', 5001)], ['body' => 'x', 'audience' => 'owners']] as $input) {
            try {
                app(PostMessage::class)->handle($this->guest, $this->item, $input);
                $this->fail('Accepted '.json_encode($input));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(ModelNotFoundException::class);
        app(ListMessages::class)->handle($this->stranger, $this->item);
    }

    public function test_messages_never_touch_item_or_list_timestamps(): void
    {
        $itemStamp = $this->item->fresh()?->updated_at?->toJSON();
        $listStamp = $this->list->fresh()?->updated_at?->toJSON();
        $this->travel(10)->minutes();

        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'hi']);
        app(PostMessage::class)->handle($this->owner, $this->item, ['body' => 'hello']);
        app(SetItemMuted::class)->handle($this->guest, $this->item, true);

        $this->assertSame($itemStamp, $this->item->fresh()?->updated_at?->toJSON());
        $this->assertSame($listStamp, $this->list->fresh()?->updated_at?->toJSON());
    }

    public function test_email_replies_post_through_the_same_action(): void
    {
        $message = app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'by mail', 'audience' => 'everyone'], MessageSource::Email, '<abc@mail.example.test>');

        $this->assertTrue($message['via_email']);
    }

    public function test_recipients_exclude_the_author_muted_followers_and_owners_for_the_guests_lane(): void
    {
        $other = $this->addGuest();
        $muted = $this->addGuest();
        app(PostMessage::class)->handle($this->owner, $this->item, ['body' => 'owner follows']);
        app(PostMessage::class)->handle($other, $this->item, ['body' => 'other follows']);
        app(PostMessage::class)->handle($muted, $this->item, ['body' => 'muted follows']);
        app(SetItemMuted::class)->handle($muted, $this->item, true);

        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'family only']);
        $guests = ItemMessage::query()->where('body', 'family only')->sole();
        $this->assertSame([$other->id], MessageRecipients::for($guests)->pluck('id')->all());

        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'ask', 'audience' => 'everyone']);
        $everyone = ItemMessage::query()->where('body', 'ask')->sole();
        $this->assertEqualsCanonicalizing([$this->owner->id, $other->id], MessageRecipients::for($everyone)->pluck('id')->all());
    }

    public function test_a_long_thread_returns_the_newest_page_and_pages_back_by_cursor(): void
    {
        $start = Carbon::parse('2026-11-01 12:00:00');
        for ($i = 0; $i < 105; $i++) {
            // Three messages a second, so the cursor must break created_at ties by id.
            ItemMessage::factory()->create([
                'item_id' => $this->item->id, 'author_id' => $this->guest->id, 'body' => "m{$i}",
                'created_at' => $start->copy()->addSeconds(intdiv($i, 3)),
            ]);
        }
        $expected = ItemMessage::query()->where('item_id', $this->item->id)->orderBy('created_at')->orderBy('id')->pluck('id')->all();

        $first = app(ListMessages::class)->handle($this->guest, $this->item);
        $this->assertCount(100, $first['messages']);
        $this->assertSame(array_slice($expected, 5), array_column($first['messages'], 'id'), 'The first page is the newest 100, oldest first.');
        $this->assertSame($expected[5], $first['next_cursor']);

        $second = app(ListMessages::class)->handle($this->guest, $this->item, ['before' => $first['next_cursor']]);
        $this->assertSame(array_slice($expected, 0, 5), array_column($second['messages'], 'id'));
        $this->assertNull($second['next_cursor']);

        // A smaller page walks the same order with no gaps or repeats.
        $walked = [];
        $cursor = null;
        do {
            $page = app(ListMessages::class)->handle($this->guest, $this->item, ['before' => $cursor, 'limit' => 7]);
            $walked = [...array_column($page['messages'], 'id'), ...$walked];
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);
        $this->assertSame($expected, $walked);

        // A post lands on the first page, however long the thread.
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'newest']);
        $latest = app(ListMessages::class)->handle($this->guest, $this->item)['messages'];
        $this->assertSame('newest', end($latest)['body'] ?? null);
    }

    public function test_message_paging_input_is_validated_and_cursors_stay_in_the_viewers_audiences(): void
    {
        $secret = ItemMessage::factory()->create(['item_id' => $this->item->id, 'author_id' => $this->guest->id, 'audience' => MessageAudience::Guests, 'created_at' => now()->subMinute()]);
        $question = ItemMessage::factory()->create(['item_id' => $this->item->id, 'author_id' => $this->guest->id, 'audience' => MessageAudience::Everyone]);
        $elsewhere = ItemMessage::factory()->create(['author_id' => $this->guest->id, 'audience' => MessageAudience::Everyone]);

        foreach ([['limit' => 0], ['limit' => 101], ['before' => str_repeat('x', 27)]] as $input) {
            try {
                app(ListMessages::class)->handle($this->guest, $this->item, $input);
                $this->fail('Accepted '.json_encode($input));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // An owner gets the same refusal for a guests-lane id as for an unknown one, or another item's.
        $refusals = [];
        foreach ([$secret->id, '01AAAAAAAAAAAAAAAAAAAAAAAA', $elsewhere->id] as $before) {
            try {
                app(ListMessages::class)->handle($this->owner, $this->item, ['before' => $before]);
                $this->fail("An owner paged from {$before}.");
            } catch (ValidationException $e) {
                $refusals[] = $e->errors();
            }
        }
        $this->assertSame(array_fill(0, 3, ['before' => ['That cursor is not part of this conversation.']]), $refusals);

        // A guest may page from either lane.
        $this->assertSame([$secret->id], array_column(app(ListMessages::class)->handle($this->guest, $this->item, ['before' => $question->id])['messages'], 'id'));
    }
}
