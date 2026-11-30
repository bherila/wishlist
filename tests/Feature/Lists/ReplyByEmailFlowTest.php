<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageSource;
use App\Mail\ThreadMessageMail;
use App\Models\ItemFollower;
use App\Models\ItemMessage;
use App\Models\ListMember;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\InboundStatus;
use App\Support\InboundMail\ReplyAddress;
use App\Support\Mail\Audience;
use Illuminate\Support\Facades\Mail;

/**
 * Post on the web → thread email with a per-recipient reply address → the recipient replies
 * from their mail client (fixture .eml) → InboundPipeline → PostMessage in the lane the email
 * belonged to → the next round of thread email.
 */
final class ReplyByEmailFlowTest extends WiringTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([$this->owner, $this->coOwner, $this->guest, $this->otherGuest] as $user) {
            ItemFollower::follow($this->item, $user);
        }
        Mail::fake();
    }

    public function test_a_guest_answers_a_family_only_email_and_it_lands_family_only(): void
    {
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Sage or navy?']);
        $email = $this->threadMailTo('gary@example.test');

        $this->assertTrue($email->hasReplyTo((string) $email->recipient->replyAddress));
        $headers = $email->headers();
        $this->assertSame('m.'.strtolower($email->data->messageId).'@reply.example.test', $headers->messageId);
        $this->assertSame('<'.ThreadMessageMail::rootId($email->data).'>', $headers->text['In-Reply-To']);
        $this->assertSame('auto-generated', $headers->text['Auto-Submitted']);
        $this->assertSame('<'.$email->recipient->unsubscribeUrl.'>', $headers->text['List-Unsubscribe']);

        Mail::fake();
        $status = $this->reply('gmail-reply.eml', $email, 'gary@example.test');

        $this->assertSame(InboundStatus::Posted, $status);
        $reply = ItemMessage::query()->where('source', MessageSource::Email->value)->sole();
        $this->assertSame($this->otherGuest->id, $reply->author_id);
        $this->assertSame(MessageAudience::Guests, $reply->audience);
        $this->assertSame("I'm in for \$40 too. Sage it is!", $reply->body);
        $this->assertSame('CAGmail0001+abc@mail.example.test', $reply->email_message_id);

        // The emailed reply is a message like any other: the first author hears of it, owners don't.
        $this->assertSame(['gwen@example.test'], $this->mailedTo());
    }

    public function test_a_guest_answering_an_ask_the_owner_email_stays_in_everyone(): void
    {
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Which size?', 'audience' => 'everyone']);
        $email = $this->threadMailTo('gary@example.test');
        Mail::fake();

        $this->assertSame(InboundStatus::Posted, $this->reply('apple-mail-reply.eml', $email, 'gary@example.test'));

        $this->assertSame(MessageAudience::Everyone, ItemMessage::query()->where('source', 'email')->sole()->audience);
        $this->assertSame(['gwen@example.test', 'olive@example.test', 'oscar@example.test'], $this->mailedTo());
    }

    public function test_an_owner_answering_by_email_lands_in_everyone(): void
    {
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Which size?', 'audience' => 'everyone']);
        $email = $this->threadMailTo('olive@example.test');
        $this->assertSame(Audience::Everyone, app(ReplyAddress::class)->resolve([(string) $email->recipient->replyAddress])?->audience);
        Mail::fake();

        $this->assertSame(InboundStatus::Posted, $this->reply('outlook-reply.eml', $email, 'olive@example.test'));

        $reply = ItemMessage::query()->where('source', 'email')->sole();
        $this->assertSame($this->owner->id, $reply->author_id);
        $this->assertSame(MessageAudience::Everyone, $reply->audience);
    }

    public function test_a_reply_after_the_member_was_removed_is_refused(): void
    {
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Sage or navy?']);
        $email = $this->threadMailTo('gary@example.test');
        app(RemoveMember::class)->handle($this->owner, ListMember::query()->where('user_id', $this->otherGuest->id)->sole());

        $this->assertSame(InboundStatus::DroppedInvalidToken, $this->reply('gmail-reply.eml', $email, 'gary@example.test'));
        $this->assertSame(0, ItemMessage::query()->where('source', 'email')->count());
    }

    private function reply(string $fixture, ThreadMessageMail $email, string $from): InboundStatus
    {
        $address = (string) $email->recipient->replyAddress;
        $token = (string) ReplyAddress::tokenFrom($address);
        $raw = (string) preg_replace('/^From: .*$/mi', 'From: Someone <'.$from.'>', $this->fixture($fixture, $token), 1);

        return app(InboundPipeline::class)->process(new InboundMessage('test', $fixture, $raw));
    }

    private function threadMailTo(string $email): ThreadMessageMail
    {
        $mail = Mail::queued(ThreadMessageMail::class, fn (ThreadMessageMail $m): bool => $m->hasTo($email))->last();
        $this->assertInstanceOf(ThreadMessageMail::class, $mail);
        $this->assertNotNull($mail->recipient->replyAddress);

        return $mail;
    }

    /** @return list<string> */
    private function mailedTo(): array
    {
        return array_values(Mail::queued(ThreadMessageMail::class)->map(fn (ThreadMessageMail $m): string => $m->recipient->email)->sort()->all());
    }
}
