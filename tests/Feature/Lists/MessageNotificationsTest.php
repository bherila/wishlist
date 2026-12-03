<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\DeleteItem;
use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\Actions\ReleaseClaim;
use App\Domain\Lists\Actions\SetItemMuted;
use App\Domain\Lists\Actions\UpdateItem;
use App\Mail\ThreadMessageMail;
use App\Models\ItemFollower;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use App\Push\WebPushTransport;
use App\Support\InboundMail\ReplyAddress;
use App\Support\Mail\Audience;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\Support\RecordingPushTransport;

/** MessagePosted → thread email and push to the right people, computed at send time. */
final class MessageNotificationsTest extends WiringTestCase
{
    private RecordingPushTransport $push;

    protected function setUp(): void
    {
        parent::setUp();
        $this->push = RecordingPushTransport::install($this->app, $this->owner, $this->coOwner, $this->guest, $this->otherGuest);
        foreach ([$this->owner, $this->coOwner, $this->guest, $this->otherGuest] as $user) {
            ItemFollower::follow($this->item, $user);
        }
        Mail::fake();
    }

    public function test_a_family_only_message_reaches_guests_and_never_an_owner(): void
    {
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'I got the sage one']);

        $this->assertSame(['gary@example.test'], $this->mailedTo());
        $mail = $this->mailFor('gary@example.test');
        $this->assertSame(Audience::Guests, $mail->data->audience);
        $this->assertSame(Audience::Guests, $this->tokenAudience($mail));
        $this->assertSame('I got the sage one', $mail->data->body);

        $this->assertSame([], $this->push->to($this->owner));
        $this->assertSame([], $this->push->to($this->coOwner));
        $this->assertSame([], $this->push->to($this->guest), 'The author is not notified.');
        $this->assertSame('I got the sage one', $this->push->to($this->otherGuest)[0]['body']);
    }

    public function test_an_ask_the_owner_message_reaches_owners_without_guest_only_detail(): void
    {
        app(ClaimItem::class)->handle($this->otherGuest, $this->item);
        Mail::fake();
        $this->push->sent = [];

        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Which colour?', 'audience' => 'everyone']);

        $this->assertSame(['gary@example.test', 'olive@example.test', 'oscar@example.test'], $this->mailedTo());
        $ownerCopy = $this->mailFor('olive@example.test');
        $this->assertNull($ownerCopy->data->guestOnlyDetail);
        $this->assertSame(Audience::Everyone, $this->tokenAudience($ownerCopy));
        $this->assertSame('Gary Guest is getting this', $this->mailFor('gary@example.test')->data->guestOnlyDetail);
        $this->assertStringNotContainsString('getting', $ownerCopy->render());
        $this->assertCount(1, $this->push->to($this->owner));
    }

    public function test_an_owner_reply_reaches_guests_and_the_co_owner(): void
    {
        app(PostMessage::class)->handle($this->owner, $this->item, ['body' => 'Any colour is fine', 'audience' => 'guests']);

        $this->assertSame(['gary@example.test', 'gwen@example.test', 'oscar@example.test'], $this->mailedTo());
        $this->assertSame(Audience::Everyone, $this->mailFor('gwen@example.test')->data->audience);
    }

    public function test_muted_followers_and_preferences_are_respected_per_channel(): void
    {
        app(SetItemMuted::class)->handle($this->otherGuest, $this->item, true);
        $third = $this->person('Tess Third', 'tess@example.test');
        ListMember::factory()->forUser($third)->guest()->create(['list_id' => $this->list->id]);
        ItemFollower::follow($this->item, $third);
        RecordingPushTransport::install($this->app, $third);
        $this->app->instance(WebPushTransport::class, $this->push);
        NotificationPreference::forUser($third)->forceFill(['messages_email' => false])->save();

        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Hello']);

        $this->assertSame([], $this->mailedTo(), 'Muted, and email turned off.');
        $this->assertSame([], $this->push->to($this->otherGuest), 'Muted stops push too.');
        $this->assertCount(1, $this->push->to($third), 'Email off leaves push on.');

        NotificationPreference::forUser($third)->forceFill(['messages_push' => false])->save();
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Again']);
        $this->assertCount(1, $this->push->to($third));
    }

    public function test_a_disabled_account_gets_no_message_mail_or_push_in_either_lane(): void
    {
        // Still a member and a follower, still holding a push device: only the account is disabled.
        $this->otherGuest->forceFill(['disabled_at' => now()])->save();
        $this->coOwner->forceFill(['disabled_at' => now()])->save();

        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Family only', 'audience' => 'guests']);
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'For the owners', 'audience' => 'everyone']);

        $this->assertSame([], $this->push->to($this->otherGuest));
        $this->assertSame([], $this->push->to($this->coOwner));
        $this->assertNotContains('gary@example.test', $this->mailedTo());
        $this->assertNotContains('oscar@example.test', $this->mailedTo());
        // The enabled owner still hears the question, so the lanes themselves still deliver.
        $this->assertSame(['For the owners'], array_column($this->push->to($this->owner), 'body'));
        $this->assertContains('olive@example.test', $this->mailedTo());
    }

    public function test_claims_and_releases_notify_nobody(): void
    {
        app(ClaimItem::class)->handle($this->guest, $this->item);
        app(ReleaseClaim::class)->handle($this->guest, $this->item);
        app(ClaimItem::class)->handle($this->otherGuest, $this->item);

        Mail::assertNothingQueued();
        Mail::assertNothingSent();
        $this->assertSame([], $this->push->sent);
    }

    public function test_an_edit_after_a_claim_sends_the_claimer_one_notice_and_owners_nothing(): void
    {
        app(ClaimItem::class)->handle($this->guest, $this->item);

        app(UpdateItem::class)->handle($this->owner, $this->item, ['notes' => 'Blue, please']);

        Mail::assertQueuedCount(2);
        $this->assertSame(['gary@example.test', 'gwen@example.test'], $this->mailedTo());
        $notice = $this->mailFor('gwen@example.test');
        $this->assertSame('Olive Owner changed this item after you claimed it.', $notice->data->body);
        $this->assertSame(Audience::Guests, $notice->data->audience);
        $this->assertSame([], $this->push->to($this->owner));
        $this->assertSame([], $this->push->to($this->coOwner));
        $this->assertCount(1, $this->push->to($this->guest));
    }

    public function test_the_notice_for_a_deleted_item_carries_no_reply_address(): void
    {
        app(ClaimItem::class)->handle($this->guest, $this->item);

        app(DeleteItem::class)->handle($this->owner, $this->item);

        $notice = $this->mailFor('gwen@example.test');
        $this->assertNull($notice->recipient->replyAddress);
        $this->assertSame(route('lists.show', $this->list->id), $notice->data->conversationUrl);
        $this->assertSame('/lists/'.$this->list->id, $this->push->to($this->guest)[0]['url']);
    }

    public function test_the_one_click_unsubscribe_link_mutes_the_item(): void
    {
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'First']);
        $url = $this->mailFor('gary@example.test')->recipient->unsubscribeUrl;

        $this->get($url)->assertOk()->assertSee('Stop emails about Dutch oven');
        $this->assertNull(ItemFollower::query()->where('user_id', $this->otherGuest->id)->value('muted_at'));

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('Emails stopped');
        $this->assertNotNull(ItemFollower::query()->where('user_id', $this->otherGuest->id)->value('muted_at'));

        Mail::fake();
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Second']);
        $this->assertSame([], $this->mailedTo());

        // Signed per recipient: another person's id in the same link is refused.
        $this->post(str_replace('/'.$this->otherGuest->id.'?', '/'.$this->guest->id.'?', $url))->assertForbidden();
        $this->post(URL::route('mail.unsubscribe', ['item' => $this->item->id, 'user' => $this->guest->id]))->assertForbidden();
    }

    public function test_the_one_click_post_needs_no_csrf_token(): void
    {
        $route = app('router')->getRoutes()->getByName('mail.unsubscribe');
        $this->assertNotNull($route);
        $this->assertContains(ValidateCsrfToken::class, $route->excludedMiddleware());
        $show = app('router')->getRoutes()->getByName('mail.unsubscribe.show');
        $this->assertNotNull($show);
        $this->assertNotContains(ValidateCsrfToken::class, $show->excludedMiddleware());
    }

    /** @return list<string> sorted addresses that were sent thread mail */
    private function mailedTo(): array
    {
        return array_values(Mail::queued(ThreadMessageMail::class)->map(fn (ThreadMessageMail $m): string => $m->recipient->email)->sort()->all());
    }

    private function mailFor(string $email): ThreadMessageMail
    {
        $mail = Mail::queued(ThreadMessageMail::class, fn (ThreadMessageMail $m): bool => $m->recipient->email === $email)->first();
        $this->assertInstanceOf(ThreadMessageMail::class, $mail, "No thread mail to {$email}.");

        return $mail;
    }

    private function tokenAudience(ThreadMessageMail $mail): ?Audience
    {
        $this->assertNotNull($mail->recipient->replyAddress);

        return app(ReplyAddress::class)->resolve([$mail->recipient->replyAddress])?->audience;
    }
}
