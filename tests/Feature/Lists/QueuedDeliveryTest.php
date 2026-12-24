<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\AddGift;
use App\Domain\Lists\Actions\CreateItem;
use App\Domain\Lists\Actions\InviteMember;
use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\StillMayRead;
use App\Jobs\SendEventReminders;
use App\Mail\EventReminderMail;
use App\Mail\GuestRecordingMail;
use App\Mail\NewItemsMail;
use App\Models\ItemFollower;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Address;
use Tests\Support\RecordingPushTransport;

/** What is queued about a list reaches only who may still read it when the queue gets to it. */
final class QueuedDeliveryTest extends WiringTestCase
{
    private RecordingPushTransport $push;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
        $this->push = RecordingPushTransport::install($this->app, $this->owner, $this->coOwner, $this->guest, $this->otherGuest);
        foreach ([$this->owner, $this->coOwner, $this->guest, $this->otherGuest] as $user) {
            ItemFollower::follow($this->item, $user);
        }
    }

    public function test_a_message_reaches_everyone_who_is_still_on_the_list(): void
    {
        $this->say('Which colour?', 'everyone');

        $this->assertSame(['gary@example.test', 'olive@example.test', 'oscar@example.test'], $this->mailed());
        $this->assertCount(1, $this->push->to($this->otherGuest));
    }

    public function test_a_message_does_not_follow_someone_who_was_removed(): void
    {
        $this->say('I got the sage one', 'guests');
        ListMember::query()->where('user_id', $this->otherGuest->id)->delete();

        $this->assertSame([], $this->mailed());
        $this->assertSame([], $this->push->sent);
    }

    public function test_a_guests_message_does_not_reach_a_guest_who_became_an_owner(): void
    {
        $this->say('I got the sage one', 'guests');
        ListMember::query()->where('user_id', $this->otherGuest->id)->update(['role' => MemberRole::Owner->value]);

        $this->assertSame([], $this->mailed());
        $this->assertSame([], $this->push->sent);
    }

    public function test_nothing_reaches_a_disabled_account(): void
    {
        $this->say('I got the sage one', 'guests');
        $this->otherGuest->forceFill(['disabled_at' => now()])->save();

        $this->assertSame([], $this->mailed());
        $this->assertSame([], $this->push->sent);
    }

    public function test_an_invitation_that_was_taken_back_is_not_sent(): void
    {
        $nell = $this->person('Nell New', 'nell@example.test');
        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'nell@example.test']);
        $this->decideRecipients();
        $this->assertSame(['nell@example.test'], $this->mailed(), 'An invitation nobody has accepted yet is sent.');

        ListMember::query()->where('user_id', $nell->id)->delete();
        $this->sent()->flush();
        app(InviteMember::class)->handle($this->owner, $this->list, ['email' => 'nell@example.test']);
        $this->decideRecipients();
        ListMember::query()->where('user_id', $nell->id)->delete();
        $this->assertSame([], $this->mailed());
    }

    public function test_the_check_is_on_every_other_email_about_a_list(): void
    {
        config(['queue.default' => 'sync']);
        Mail::fake();
        NotificationPreference::forUser($this->guest)->forceFill(['new_items_email' => true, 'reminders_email' => true])->save();
        app(CreateItem::class)->handle($this->owner, $this->list, ['name' => 'Kettle']);
        $this->list->forceFill(['event_date' => today()->addDays(7)])->save();
        app()->call([new SendEventReminders, 'handle']);
        app(AddGift::class)->handle($this->otherGuest, $this->list, [
            'name' => 'Scarf', 'on_behalf_of' => ListMember::query()->where('user_id', $this->guest->id)->sole()->id,
        ]);

        foreach ([NewItemsMail::class, EventReminderMail::class, GuestRecordingMail::class] as $mailable) {
            $mail = Mail::queued($mailable, fn (Mailable $m): bool => $m->hasTo($this->guest->email))->sole();
            $this->assertEquals([StillMayRead::of($this->guest, $this->list, MessageAudience::Guests)], $mail->middleware, $mailable);
        }
    }

    private function say(string $body, string $audience): void
    {
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => $body, 'audience' => $audience]);
        $this->decideRecipients();
    }

    /** Run the listener, which is queued too, so that what waits is each email and push it chose to send. */
    private function decideRecipients(): void
    {
        $this->assertSame(1, Queue::size());
        $this->work(['--once' => true]);
        $this->assertGreaterThan(0, Queue::size());
        $this->assertCount(0, $this->sent()->messages());
        $this->assertSame([], $this->push->sent);
    }

    /** @return list<string> who was emailed once the queue is empty, in order */
    private function mailed(): array
    {
        $this->work(['--stop-when-empty' => true]);
        $this->assertSame(0, Queue::size());
        $this->assertDatabaseCount('failed_jobs', 0);
        $to = $this->sent()->messages()->flatMap(fn ($m): array => array_map(fn (Address $a): string => $a->getAddress(), $m->getEnvelope()->getRecipients()))->all();
        sort($to);

        return $to;
    }

    /** @param  array<string, bool>  $options */
    private function work(array $options): void
    {
        // The suite runs in one process, which can be past the worker's default memory limit.
        $this->assertSame(0, Artisan::call('queue:work', [...$options, '--sleep' => 0, '--memory' => 2048]));
    }

    private function sent(): ArrayTransport
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport;
    }
}
