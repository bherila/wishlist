<?php

namespace Tests\Feature\Privacy;

use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\DeleteItem;
use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\Actions\ReleaseClaim;
use App\Domain\Lists\Actions\UpdateItem;
use App\Domain\Lists\Mail\ListThreads;
use App\Mail\HeldReplyMail;
use App\Mail\ThreadMessageMail;
use App\Models\ItemFollower;
use App\Models\ItemMessage;
use App\Models\NotificationPreference;
use App\Push\NotificationType;
use App\Push\WebPushTransport;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\InboundStatus;
use App\Support\InboundMail\ReplyAddress;
use App\Support\Mail\Audience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\Support\OwnerSurfaces\OwnerInbox;
use Tests\Support\RecordingPushTransport;
use Tests\TestCase;

/**
 * The owner-blind census, end to end through the queue: owners who follow every item and
 * switched on every notification, while guests claim, put back, talk in the family-only lane
 * (on the web and by email reply), and the owner edits and deletes claimed items. The owners'
 * mailbox and push devices stay empty. Then a question to the owner reaches them, and carries
 * none of what came before.
 */
final class OwnerNotificationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_owners_hear_nothing_of_claims_or_family_only_talk(): void
    {
        config(['inbound-mail.reply_domain' => 'reply.example.test', 'inbound-mail.trusted_authserv_id' => null]);
        $f = CensusFixture::seed();
        foreach ([$f->owner, $f->coOwner, $f->guest, $f->otherGuest] as $user) {
            foreach ([$f->claimedItem, $f->partialItem, $f->plainItem] as $item) {
                ItemFollower::follow($item, $user);
            }
            $all = [];
            foreach (NotificationType::cases() as $type) {
                $all[$type->emailColumn()] = true;
                $all[$type->pushColumn()] = true;
            }
            NotificationPreference::forUser($user)->forceFill($all)->save();
        }

        $owners = OwnerInbox::capture($f, function () use ($f): void {
            app(ClaimItem::class)->handle($f->guest, $f->plainItem);
            app(ClaimItem::class)->handle($f->otherGuest, $f->partialItem, 5);
            app(ReleaseClaim::class)->handle($f->guest, $f->claimedItem);
            app(ClaimItem::class)->handle($f->guest, $f->claimedItem);
            foreach ([$f->claimedItem, $f->partialItem, $f->plainItem] as $item) {
                app(PostMessage::class)->handle($f->guest, $item, ['body' => CensusFixture::GUESTS_SENTINEL.' family only']);
            }
            $this->replyByEmail($f);
            $this->holdForgedReply($f);
            app(UpdateItem::class)->handle($f->owner, $f->claimedItem, ['notes' => 'Green now']);
            app(DeleteItem::class)->handle($f->owner, $f->partialItem);
        });

        $this->assertSame([], $owners['mail'], 'An owner was mailed about guest activity.');
        $this->assertSame([], $owners['push'], 'An owner was pushed about guest activity.');

        // The pipeline was live: guests heard all of it.
        $guestMail = Mail::queued(ThreadMessageMail::class, fn (ThreadMessageMail $m): bool => $m->hasTo($f->otherGuest->email));
        $this->assertGreaterThanOrEqual(5, $guestMail->count());
        $this->assertTrue(Mail::queued(HeldReplyMail::class, fn (HeldReplyMail $m): bool => $m->hasTo($f->guest->email))->isNotEmpty());
        $push = app(WebPushTransport::class);
        $this->assertInstanceOf(RecordingPushTransport::class, $push);
        $this->assertNotEmpty($push->to($f->otherGuest));

        // A question to the owner does reach them, stripped of everything above.
        $owners = OwnerInbox::capture($f, function () use ($f): void {
            app(PostMessage::class)->handle($f->otherGuest, $f->claimedItem, ['body' => 'CANARY-SECOND-QUESTION', 'audience' => 'everyone']);
        });
        $this->assertCount(2, $owners['mail']);
        $this->assertCount(2, $owners['push']);
        foreach ([...$owners['mail'], json_encode($owners['push'], JSON_UNESCAPED_SLASHES) ?: ''] as $output) {
            $this->assertStringContainsString('CANARY-SECOND-QUESTION', $output);
            foreach (CensusFixture::FORBIDDEN_PATTERNS as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $output);
            }
        }
    }

    /** otherGuest answers their family-only thread email; it lands in the family-only lane. */
    private function replyByEmail(CensusFixture $f): void
    {
        $mail = Mail::queued(ThreadMessageMail::class, fn (ThreadMessageMail $m): bool => $m->hasTo($f->otherGuest->email)
            && $m->data->audience === Audience::Guests && $m->recipient->replyAddress !== null)->last();
        $this->assertInstanceOf(ThreadMessageMail::class, $mail);
        $address = (string) $mail->recipient->replyAddress;

        $raw = "From: Gary Guest <{$f->otherGuest->email}>\r\nTo: {$address}\r\nMessage-ID: <flow-reply@example.test>\r\n"
            ."Subject: Re: item\r\nContent-Type: text/plain\r\n\r\n".CensusFixture::GUESTS_SENTINEL." by email\r\n";
        $this->assertSame(InboundStatus::Posted, app(InboundPipeline::class)->process(new InboundMessage('flow', 'reply', $raw)));
        $this->assertSame(Audience::Guests->value, ItemMessage::query()->where('email_message_id', 'flow-reply@example.test')->sole()->audience->value);
    }

    /** Someone else answers with the guest's reply address: held, and only the guest is told. */
    private function holdForgedReply(CensusFixture $f): void
    {
        $issued = app(ReplyAddress::class)->issue(ListThreads::subject($f->plainItem), $f->guest->id, Audience::Guests);
        $raw = "From: someone@forged.example.test\r\nTo: r-{$issued->token}@reply.example.test\r\nMessage-ID: <flow-forged@example.test>\r\n"
            ."Subject: Re: item\r\nContent-Type: text/plain\r\n\r\n".CensusFixture::GUESTS_SENTINEL." forged\r\n";
        $this->assertSame(InboundStatus::Held, app(InboundPipeline::class)->process(new InboundMessage('flow', 'forged', $raw)));
    }
}
