<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\ClaimItem;
use App\Jobs\SendEventReminders;
use App\Mail\EventReminderMail;
use App\Models\Item;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Support\FailOnceMailFake;
use Tests\Support\RecordingPushTransport;

/** `lists:send-reminders`: a week before a list's date, opted-in guests hear once; owners never. */
final class EventRemindersTest extends WiringTestCase
{
    private RecordingPushTransport $push;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->push = RecordingPushTransport::install($this->app, $this->owner, $this->coOwner, $this->guest, $this->otherGuest);
        // Owners turn everything on: they must still hear nothing.
        foreach ([$this->owner, $this->coOwner] as $owner) {
            NotificationPreference::forUser($owner)->forceFill(['reminders_email' => true, 'reminders_push' => true])->save();
        }
        $this->list->forceFill(['event_date' => today()->addDays(7)])->save();
        // 1 of 3 units claimed: "2 of 3 still available" across the list.
        $set = Item::factory()->create(['list_id' => $this->list->id, 'name' => 'Napkins', 'quantity' => 2]);
        app(ClaimItem::class)->handle($this->otherGuest, $set);
    }

    public function test_opted_in_guests_get_one_reminder_with_the_counts_and_owners_get_nothing(): void
    {
        NotificationPreference::forUser($this->otherGuest)->forceFill(['reminders_email' => false, 'reminders_push' => true])->save();

        $this->runReminders();

        Mail::assertQueuedCount(1);
        $mail = Mail::queued(EventReminderMail::class)->sole();
        $this->assertTrue($mail->hasTo('gwen@example.test'));
        $html = $mail->render();
        $this->assertStringContainsString('Birthday list is a week away', $html);
        $this->assertStringContainsString('2 of 3 still available', $html);
        $this->assertStringContainsString('Olive Owner', $html);
        $this->assertSame('Birthday list is a week away', $this->push->to($this->guest)[0]['title']);
        $this->assertStringContainsString('2 of 3 still available', $this->push->to($this->guest)[0]['body']);
        $this->assertCount(1, $this->push->to($this->otherGuest), 'Push is its own switch.');
        $this->assertSame([], $this->push->to($this->owner));
        $this->assertSame([], $this->push->to($this->coOwner));

        // Idempotent per (list, guest, date): the same day again, or an overlap, reminds nobody.
        $this->runReminders();
        Mail::assertQueuedCount(1);
        $this->assertCount(1, $this->push->to($this->guest));
        $this->assertCount(1, $this->push->to($this->otherGuest));
    }

    public function test_only_lists_exactly_a_week_out_and_open_are_reminded(): void
    {
        foreach ([6, 8] as $days) {
            $this->list->forceFill(['event_date' => today()->addDays($days)])->save();
            $this->runReminders();
        }
        $this->list->forceFill(['event_date' => today()->addDays(7), 'archived_at' => now()])->save();
        $this->runReminders();

        Mail::assertNothingQueued();
        $this->assertSame([], $this->push->sent);
    }

    public function test_a_moved_date_gets_its_own_reminder(): void
    {
        $this->runReminders();
        Mail::assertQueuedCount(2);

        // The owner moves the party a day later; tomorrow's run is a week before the new date.
        $this->list->forceFill(['event_date' => today()->addDays(8)])->save();
        app()->call([new SendEventReminders(today()->addDay()->toDateString()), 'handle']);

        Mail::assertQueuedCount(4);
    }

    public function test_unopened_invitations_disabled_accounts_and_removed_guests_hear_nothing(): void
    {
        $invited = $this->person('Ivy Invited', 'ivy@example.test');
        ListMember::factory()->forUser($invited)->guest()->create(['list_id' => $this->list->id, 'joined_at' => null]);
        $this->otherGuest->forceFill(['disabled_at' => now()])->save();
        ListMember::query()->where('list_id', $this->list->id)->where('user_id', $this->guest->id)->update(['removed_at' => now()]);

        $this->runReminders();

        Mail::assertNothingQueued();
        $this->assertSame([], $this->push->sent);
    }

    public function test_a_run_that_fails_part_way_reminds_the_rest_on_retry_and_nobody_twice(): void
    {
        // The mailer fails on the second guest's mail, once: the first guest has had theirs.
        FailOnceMailFake::install('gary@example.test');

        try {
            app()->call([new SendEventReminders, 'handle']);
            $this->fail('The run should have failed part-way.');
        } catch (RuntimeException) {
        }
        app()->call([new SendEventReminders, 'handle']);

        $this->assertCount(1, Mail::queued(EventReminderMail::class, fn (EventReminderMail $m): bool => $m->hasTo('gwen@example.test')));
        $this->assertCount(1, Mail::queued(EventReminderMail::class, fn (EventReminderMail $m): bool => $m->hasTo('gary@example.test')));
        $this->assertCount(1, $this->push->to($this->guest));
        $this->assertCount(1, $this->push->to($this->otherGuest));
    }

    public function test_it_runs_daily_from_the_scheduler_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'lists:send-reminders'))
            ->sole();

        $this->assertSame('0 16 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    private function runReminders(): void
    {
        $this->assertSame(0, Artisan::call('lists:send-reminders'), Artisan::output());
    }
}
