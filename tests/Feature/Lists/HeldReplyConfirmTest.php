<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\Mail\ListThreads;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageSource;
use App\Domain\Lists\StillMayRead;
use App\Mail\HeldReplyMail;
use App\Models\InboundEmail;
use App\Models\ItemMessage;
use App\Models\ListMember;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\InboundStatus;
use App\Support\InboundMail\ReplyAddress;
use App\Support\Mail\Audience;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * A reply sent with a guest's reply address from another address: held, the bound address gets a
 * signed link, the page shows the reply without posting it, and confirming posts it once.
 */
final class HeldReplyConfirmTest extends WiringTestCase
{
    private const BODY = 'Actually I already bought this, everyone can stop.';

    public function test_a_held_reply_is_confirmed_from_the_bound_address_and_posted_once(): void
    {
        Mail::fake();
        $this->assertSame(InboundStatus::Held, $this->processForged());
        $this->assertDatabaseCount('item_messages', 0);

        $url = $this->confirmUrlFromMail();

        // Viewing (or a mail scanner following the link) posts nothing.
        $this->get($url)->assertOk()->assertSee(self::BODY)->assertSee('Post my reply')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('item_messages', 0);

        $this->post($url)->assertOk()->assertSee('Your reply is posted');
        $message = ItemMessage::query()->sole();
        $this->assertSame($this->guest->id, $message->author_id);
        $this->assertSame(MessageAudience::Guests, $message->audience);
        $this->assertSame(MessageSource::Email, $message->source);
        $this->assertSame(self::BODY, $message->body);

        // A second confirmation (another tab, a double click) does not post again.
        $this->post($url)->assertOk()->assertSee('Your reply is posted');
        $this->get($url)->assertOk()->assertDontSee('Post my reply');
        $this->assertSame(1, ItemMessage::query()->count());
    }

    public function test_the_link_must_be_signed_unexpired_and_untampered(): void
    {
        Mail::fake();
        $this->processForged();
        $url = $this->confirmUrlFromMail();
        $row = InboundEmail::query()->sole();

        $this->get(route('mail.held-replies.show', ['inboundEmail' => $row->id]))->assertForbidden();
        $this->post(str_replace('/'.$row->id.'?', '/'.($row->id + 1).'?', $url))->assertForbidden();

        $this->travel(8)->days();
        $this->post($url)->assertForbidden();
        $this->assertSame(InboundStatus::Held, $row->refresh()->status);
        $this->assertDatabaseCount('item_messages', 0);
    }

    public function test_the_emailed_link_survives_a_proxy_that_changes_scheme_and_host(): void
    {
        Mail::fake();
        URL::forceRootUrl('https://lists.example.test');
        $this->processForged();
        $url = $this->confirmUrlFromMail();
        URL::forceRootUrl(null);
        $this->assertSame('lists.example.test', parse_url($url, PHP_URL_HOST));

        // The app behind a proxy sees plain http on an internal host.
        $internal = 'http://app.internal.example.test'.parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->get($internal)->assertOk()->assertSee(self::BODY);
    }

    public function test_a_removed_member_cannot_release_their_held_reply(): void
    {
        Mail::fake();
        $this->processForged();
        $url = $this->confirmUrlFromMail();
        app(RemoveMember::class)->handle(
            $this->owner,
            ListMember::query()->where('user_id', $this->guest->id)->sole(),
        );

        $this->post($url)->assertOk()->assertSee("This reply can't be posted", false);
        $this->assertDatabaseCount('item_messages', 0);
    }

    private function processForged(): InboundStatus
    {
        $issued = app(ReplyAddress::class)->issue(ListThreads::subject($this->item), $this->guest->id, Audience::Guests);

        return app(InboundPipeline::class)->process(new InboundMessage('test', 'forged-1', $this->fixture('forged-from.eml', $issued->token)));
    }

    private function confirmUrlFromMail(): string
    {
        $url = null;
        Mail::assertQueued(HeldReplyMail::class, function (HeldReplyMail $mail) use (&$url): bool {
            $url = $mail->data->confirmUrl;
            $this->assertEquals([StillMayRead::of($this->guest, $this->list, MessageAudience::Everyone)], $mail->middleware);

            return $mail->hasTo('gwen@example.test') && ! $mail->hasTo('pat-lookalike@forged.example.test');
        });
        $this->assertIsString($url);
        $this->assertTrue(URL::isValidUrl($url));

        return $url;
    }
}
