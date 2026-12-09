<?php

namespace Tests\Feature\InboundMail;

use App\Mail\Data\EarlierMessage;
use App\Mail\Data\InvitationData;
use App\Mail\Data\ThreadMailRecipient;
use App\Mail\Data\ThreadMessageData;
use App\Mail\InvitationMail;
use App\Mail\ThreadMessageMail;
use App\Support\InboundMail\ReplySubject;
use App\Support\Mail\Audience;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

final class ThreadMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['inbound-mail.reply_domain' => 'reply.example.test', 'mail.from.address' => 'hello@example.test', 'app.name' => 'Wishlist']);
    }

    public function test_thread_mail_carries_threading_auto_submitted_unsubscribe_and_the_reply_token(): void
    {
        $mail = new ThreadMessageMail($this->data(Audience::Guests), $this->recipient(ownerSide: false));
        $this->assertInstanceOf(ShouldQueue::class, $mail);

        $email = $this->send($mail);
        $headers = $email->getHeaders();

        $root = ThreadMessageMail::rootId($this->data(Audience::Guests));
        $this->assertSame('<m.01jmsg@reply.example.test>', $headers->get('Message-ID')?->getBodyAsString());
        $this->assertSame('<'.$root.'>', $headers->get('In-Reply-To')?->getBodyAsString());
        $this->assertStringContainsString('<'.$root.'>', (string) $headers->get('References')?->getBodyAsString());
        $this->assertSame('auto-generated', $headers->get('Auto-Submitted')?->getBodyAsString());
        $this->assertSame('All', $headers->get('X-Auto-Response-Suppress')?->getBodyAsString());
        $this->assertSame('<https://app.example.test/unsubscribe/abc>', $headers->get('List-Unsubscribe')?->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')?->getBodyAsString());
        $this->assertSame('r-abcdefghijklmnopqrstuvwxyz@reply.example.test', $email->getReplyTo()[0]->getAddress());
        $this->assertSame('Jordan via Wishlist', $email->getFrom()[0]->getName());
        $this->assertSame('Re: Dutch oven · Birthday list', $email->getSubject());

        $html = (string) $email->getHtmlBody();
        $this->assertStringContainsString('Claimed by Morgan', $html);
        $this->assertStringContainsString('Avery never does.', $html);
        $this->assertStringContainsString('Riley and I are getting this one', $html);
        $this->assertStringNotContainsString('a question for the owner', $html);
        $this->assertStringContainsString('Count me in for $50.', (string) $email->getTextBody());
    }

    public function test_a_pinned_message_id_domain_keeps_the_thread_root_when_the_reply_domain_moves(): void
    {
        config(['inbound-mail.reply_domain' => 'example.test', 'inbound-mail.message_id_domain' => null]);
        $before = ThreadMessageMail::rootId($this->data(Audience::Guests));
        $this->assertStringEndsWith('@example.test', $before);

        config(['inbound-mail.reply_domain' => 'reply.example.test']);
        $this->assertNotSame($before, ThreadMessageMail::rootId($this->data(Audience::Guests)));

        config(['inbound-mail.message_id_domain' => ' Example.Test ']);
        $this->assertSame($before, ThreadMessageMail::rootId($this->data(Audience::Guests)));
        $email = $this->send(new ThreadMessageMail($this->data(Audience::Guests), $this->recipient(ownerSide: false)));
        $this->assertSame('<m.01jmsg@example.test>', $email->getHeaders()->get('Message-ID')?->getBodyAsString());
        // The reply address follows the reply domain, not the Message-ID domain.
        $this->assertSame('r-abcdefghijklmnopqrstuvwxyz@reply.example.test', $email->getReplyTo()[0]->getAddress());
    }

    public function test_the_two_lanes_thread_separately(): void
    {
        $this->assertNotSame(
            ThreadMessageMail::rootId($this->data(Audience::Guests)),
            ThreadMessageMail::rootId($this->data(Audience::Everyone)),
        );
    }

    public function test_an_owner_never_receives_guests_mail_or_claim_details(): void
    {
        try {
            new ThreadMessageMail($this->data(Audience::Guests), $this->recipient(ownerSide: true));
            $this->fail('A guests message was addressed to an owner.');
        } catch (InvalidArgumentException) {
            // expected
        }

        $email = $this->send(new ThreadMessageMail($this->data(Audience::Everyone), $this->recipient(ownerSide: true)));
        foreach ([(string) $email->getHtmlBody(), (string) $email->getTextBody()] as $body) {
            $this->assertStringNotContainsString('Claimed by', $body);
            $this->assertStringNotContainsString('Riley and I are getting this one', $body);
            $this->assertStringContainsString('a question for the owner', $body);
        }
    }

    public function test_the_invitation_mail_renders_the_list_and_note(): void
    {
        $email = $this->send(new InvitationMail(new InvitationData(
            inviterName: 'Avery',
            inviteeEmail: 'morgan@example.test',
            listTitle: "Avery's birthday list 2027",
            occasionLabel: 'Birthday',
            listUrl: 'https://app.example.test/lists/01JLIST',
            eventDateLabel: 'March 14, 2027',
            itemCount: 6,
            note: 'Made a list so nobody has to guess! <b>Love</b> you all.',
        )));

        $this->assertSame("Avery invited you to Avery's birthday list 2027", $email->getSubject());
        $this->assertSame('morgan@example.test', $email->getTo()[0]->getAddress());
        $html = (string) $email->getHtmlBody();
        $this->assertStringContainsString('Birthday · March 14, 2027 · 6 items', $html);
        $this->assertStringContainsString('&lt;b&gt;Love&lt;/b&gt;', $html);
        $this->assertStringContainsString('https://app.example.test/lists/01JLIST', $html);
        $this->assertStringContainsString("Avery's birthday list 2027", (string) $email->getTextBody());
        $this->assertStringContainsString('Claim what you', $html);
    }

    public function test_a_co_owner_invitation_says_nothing_about_what_guests_do(): void
    {
        $email = $this->send(new InvitationMail(new InvitationData(
            inviterName: 'Avery',
            inviteeEmail: 'sam@example.test',
            listTitle: 'Wedding registry',
            occasionLabel: 'Wedding',
            listUrl: 'https://app.example.test/lists/01JLIST',
            inviteeIsOwner: true,
        )));

        foreach ([(string) $email->getHtmlBody(), (string) $email->getTextBody()] as $body) {
            $this->assertStringContainsString("You're an owner of this list", $body);
            $this->assertStringNotContainsStringIgnoringCase('claim', $body);
        }
    }

    public function test_an_owner_side_mailable_holds_no_guest_only_data_even_in_its_view_data(): void
    {
        $mail = new ThreadMessageMail($this->data(Audience::Everyone), $this->recipient(ownerSide: true));

        $this->assertNull($mail->data->guestOnlyDetail);
        $this->assertSame([Audience::Everyone], array_map(fn (EarlierMessage $m): Audience => $m->audience, $mail->data->earlier));
        $this->assertStringNotContainsString('Riley and I', (string) json_encode($mail->buildViewData()));
    }

    private function send(Mailable $mailable): Email
    {
        Mail::mailer('array')->sendNow($mailable);
        /** @var ArrayTransport $transport */
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $message = $transport->messages()->last();
        $this->assertNotNull($message);
        $email = $message->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function data(Audience $audience): ThreadMessageData
    {
        return new ThreadMessageData(
            subject: new ReplySubject('item', '01JITEM'),
            audience: $audience,
            messageId: '01JMSG',
            listTitle: 'Birthday list',
            ownerName: 'Avery',
            itemName: 'Dutch oven',
            authorName: 'Jordan',
            body: 'Count me in for $50.',
            postedAt: CarbonImmutable::parse('2026-11-30 11:02'),
            conversationUrl: 'https://app.example.test/items/01JITEM',
            settingsUrl: 'https://app.example.test/settings/notifications',
            itemDetail: 'about $420',
            guestOnlyDetail: 'Claimed by Morgan',
            earlier: [
                new EarlierMessage('Morgan', 'Riley and I are getting this one.', Audience::Guests),
                new EarlierMessage('Morgan', 'a question for the owner', Audience::Everyone),
            ],
        );
    }

    private function recipient(bool $ownerSide): ThreadMailRecipient
    {
        return new ThreadMailRecipient('casey@example.test', 'Casey', $ownerSide, 'r-abcdefghijklmnopqrstuvwxyz@reply.example.test', 'https://app.example.test/unsubscribe/abc');
    }
}
