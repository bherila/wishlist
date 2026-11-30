<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\CreateItem;
use App\Jobs\AnnounceNewItems;
use App\Mail\NewItemsMail;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use App\Push\SendsPush;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\MailFake;
use RuntimeException;
use Tests\Support\RecordingPushTransport;

/** ItemAdded → a delayed digest to guests who turned on "new items on shared lists". */
final class NewItemsAnnouncementTest extends WiringTestCase
{
    public function test_guests_who_opted_in_get_one_digest_and_owners_get_nothing(): void
    {
        Mail::fake();
        $push = RecordingPushTransport::install($this->app, $this->owner, $this->coOwner, $this->guest, $this->otherGuest);
        foreach ([$this->owner, $this->coOwner, $this->guest] as $user) {
            NotificationPreference::forUser($user)->forceFill(['new_items_email' => true, 'new_items_push' => true])->save();
        }
        NotificationPreference::forUser($this->otherGuest)->forceFill(['new_items_email' => false, 'new_items_push' => true])->save();

        Queue::fake([AnnounceNewItems::class]);
        app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Kettle']);
        app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Toaster']);
        // One job per list while one is waiting (the second item joins it), delayed so the owner can keep adding.
        Queue::assertPushed(AnnounceNewItems::class, 1);
        $job = Queue::pushedJobs()[AnnounceNewItems::class][0]['job'];
        $this->assertInstanceOf(AnnounceNewItems::class, $job);
        $this->assertSame($this->list->id, $job->uniqueId());
        $this->assertNotNull($job->delay);

        $job->handle(app(SendsPush::class));

        Mail::assertQueuedCount(1);
        Mail::assertQueued(NewItemsMail::class, fn (NewItemsMail $m): bool => $m->hasTo('gwen@example.test')
            && $m->data->itemNames === ['Dutch oven', 'Kettle', 'Toaster'] && $m->data->ownerName === 'Olive Owner');
        $this->assertSame([], $push->to($this->owner));
        $this->assertSame([], $push->to($this->coOwner));
        $this->assertSame('3 new items on Birthday list', $push->to($this->guest)[0]['title']);
        $this->assertCount(1, $push->to($this->otherGuest), 'Push is its own switch.');

        // The next digest names only what was added since.
        Mail::fake();
        app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Blender']);
        (new AnnounceNewItems($this->list->id))->handle(app(SendsPush::class));
        Mail::assertQueued(NewItemsMail::class, fn (NewItemsMail $m): bool => $m->data->itemNames === ['Blender']);

        // Nothing new, nothing sent.
        Mail::fake();
        (new AnnounceNewItems($this->list->id))->handle(app(SendsPush::class));
        Mail::assertNothingQueued();
    }

    public function test_by_default_nobody_is_told_and_unopened_invitations_never_are(): void
    {
        Mail::fake();
        $invited = $this->person('Ivy Invited', 'ivy@example.test');
        ListMember::factory()->forUser($invited)->guest()->create(['list_id' => $this->list->id, 'joined_at' => null]);
        NotificationPreference::forUser($invited)->forceFill(['new_items_email' => true])->save();

        app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Kettle']);

        Mail::assertNothingQueued();
    }

    public function test_a_digest_that_fails_part_way_tells_the_rest_on_retry_and_nobody_twice(): void
    {
        $push = RecordingPushTransport::install($this->app, $this->guest, $this->otherGuest);
        foreach ([$this->guest, $this->otherGuest] as $user) {
            NotificationPreference::forUser($user)->forceFill(['new_items_email' => true, 'new_items_push' => true])->save();
        }
        Queue::fake([AnnounceNewItems::class]);
        app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Kettle']);

        // The mailer fails on the second guest's digest, once: the first guest has had theirs.
        $failing = new class(app(MailManager::class)) extends MailFake
        {
            public bool $failed = false;

            public function queue($view, $queue = null)
            {
                if (! $this->failed && $view instanceof Mailable && $view->hasTo('gary@example.test')) {
                    $this->failed = true;
                    throw new RuntimeException('mail provider unavailable');
                }

                return parent::queue($view, $queue);
            }
        };
        Mail::swap($failing);

        try {
            (new AnnounceNewItems($this->list->id))->handle(app(SendsPush::class));
            $this->fail('The digest should have failed part-way.');
        } catch (RuntimeException) {
        }
        Mail::assertQueued(NewItemsMail::class, fn (NewItemsMail $m): bool => $m->hasTo('gwen@example.test'));
        Mail::assertNotQueued(NewItemsMail::class, fn (NewItemsMail $m): bool => $m->hasTo('gary@example.test'));

        // The retry (the queue runs the job again) reaches the guest who was missed, with the same
        // items, and does not mail or push the first guest again.
        (new AnnounceNewItems($this->list->id))->handle(app(SendsPush::class));
        Mail::assertQueued(NewItemsMail::class, fn (NewItemsMail $m): bool => $m->hasTo('gary@example.test')
            && $m->data->itemNames === ['Dutch oven', 'Kettle']);
        Mail::assertQueued(NewItemsMail::class, 2);
        $this->assertCount(1, Mail::queued(NewItemsMail::class, fn (NewItemsMail $m): bool => $m->hasTo('gwen@example.test')));
        $this->assertCount(1, $push->to($this->guest));
        $this->assertCount(1, $push->to($this->otherGuest));

        // A third run has nothing left to say to anyone.
        (new AnnounceNewItems($this->list->id))->handle(app(SendsPush::class));
        Mail::assertQueued(NewItemsMail::class, 2);
        $this->assertCount(1, $push->to($this->guest));
    }
}
