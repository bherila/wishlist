<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Actions\DeleteItem;
use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\Actions\SetItemMuted;
use App\Domain\Lists\Mail\EmailHeldReplyNotifier;
use App\Domain\Lists\Mail\ListFollowerDirectory;
use App\Domain\Lists\Mail\ListReplyParticipants;
use App\Domain\Lists\Mail\ListThreads;
use App\Domain\Lists\Mail\PostEmailedReply;
use App\Domain\Lists\Mail\ThreadMessages;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageSource;
use App\Mail\HeldReplyMail;
use App\Mail\Recipients\Follower;
use App\Mail\Recipients\FollowerDirectory;
use App\Models\InboundEmail;
use App\Models\Item;
use App\Models\ItemFollower;
use App\Models\ItemMessage;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use App\Models\ReplyToken;
use App\Models\WishList;
use App\Support\InboundMail\AcceptedReply;
use App\Support\InboundMail\Contracts\HeldReplyNotifier;
use App\Support\InboundMail\Contracts\ReplyHandler;
use App\Support\InboundMail\Contracts\ReplyParticipants;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\InboundStatus;
use App\Support\InboundMail\ReplyAddress;
use App\Support\Mail\Audience;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Mail;

/** The domain adapters behind the mail layer's contracts (docs/MAIL.md, "Binding the domain"). */
final class MailAdaptersTest extends WiringTestCase
{
    public function test_the_domain_adapters_replace_the_defaults(): void
    {
        $this->assertInstanceOf(PostEmailedReply::class, app(ReplyHandler::class));
        $this->assertInstanceOf(ListReplyParticipants::class, app(ReplyParticipants::class));
        $this->assertInstanceOf(EmailHeldReplyNotifier::class, app(HeldReplyNotifier::class));
        $this->assertInstanceOf(ListFollowerDirectory::class, app(FollowerDirectory::class));
    }

    public function test_the_thread_mail_detail_line_lists_the_items_details_then_its_price_then_its_options(): void
    {
        $message = ItemMessage::query()->create(['item_id' => $this->item->id, 'author_id' => $this->guest->id, 'audience' => MessageAudience::Guests, 'body' => 'Which colour?', 'source' => MessageSource::Web]);
        $this->assertSame('about $45', app(ThreadMessages::class)->data($message)->itemDetail);

        $this->item->update(['specs' => [['name' => 'Size', 'value' => '5.5 qt'], ['name' => 'Colour', 'value' => 'Cerise', 'flexible' => true]]]);
        $this->assertSame('Size: 5.5 qt · Colour: Cerise (or similar) · about $45', app(ThreadMessages::class)->data($message->refresh())->itemDetail);

        $this->item->update(['specs' => null, 'options' => [['name' => 'Staub 5.5 qt'], ['name' => 'Lodge 6 qt']]]);
        $this->assertSame('about $45 · 2 other options', app(ThreadMessages::class)->data($message->refresh())->itemDetail);
    }

    public function test_a_guest_reply_posts_in_the_token_audience_through_post_message(): void
    {
        app(PostEmailedReply::class)->handle($this->reply($this->guest->id, Audience::Everyone, 'Is blue OK?', 'msg-1@example.test'));

        $message = ItemMessage::query()->sole();
        $this->assertSame(MessageAudience::Everyone, $message->audience);
        $this->assertSame(MessageSource::Email, $message->source);
        $this->assertSame('msg-1@example.test', $message->email_message_id);
        $this->assertSame($this->guest->id, $message->author_id);
        $this->assertSame('Is blue OK?', $message->body);
    }

    public function test_an_owner_reply_lands_in_everyone_even_on_a_guests_token(): void
    {
        app(PostEmailedReply::class)->handle($this->reply($this->owner->id, Audience::Guests, 'Thanks all', 'msg-2@example.test'));

        $this->assertSame(MessageAudience::Everyone, ItemMessage::query()->sole()->audience);
    }

    public function test_a_removed_member_or_a_deleted_item_is_refused(): void
    {
        $member = ListMember::query()->where('user_id', $this->guest->id)->sole();
        app(RemoveMember::class)->handle($this->owner, $member);

        try {
            app(PostEmailedReply::class)->handle($this->reply($this->guest->id, Audience::Guests, 'Still here?', 'msg-3@example.test'));
            $this->fail('A removed member posted by email.');
        } catch (ModelNotFoundException) {
        }

        app(DeleteItem::class)->handle($this->owner, $this->item);
        $this->expectException(ModelNotFoundException::class);
        app(PostEmailedReply::class)->handle($this->reply($this->otherGuest->id, Audience::Guests, 'Gone?', 'msg-4@example.test'));
    }

    public function test_a_resumed_delivery_does_not_post_twice(): void
    {
        $reply = $this->reply($this->guest->id, Audience::Guests, 'Once only', 'msg-5@example.test');

        app(PostEmailedReply::class)->handle($reply);
        app(PostEmailedReply::class)->handle($reply);

        $this->assertSame(1, ItemMessage::query()->count());
    }

    public function test_a_poll_resuming_a_row_whose_reply_was_already_posted_posts_nothing_more(): void
    {
        $issued = app(ReplyAddress::class)->issue(ListThreads::subject($this->item), $this->guest->id, Audience::Guests);
        $raw = str_replace('Pat Example <Pat@Example.test>', 'Gwen Guest <gwen@example.test>', $this->fixture('gmail-reply.eml', $issued->token));
        $message = new InboundMessage('test', 'INBOX:1', $raw);
        $first = app(InboundPipeline::class)->process($message);
        $this->assertSame(InboundStatus::Posted, $first);
        // The worker died after posting but before recording the outcome.
        InboundEmail::query()->update(['status' => InboundStatus::Processing->value, 'updated_at' => now()->subHour()]);

        $resumed = app(InboundPipeline::class)->process($message);

        $this->assertSame(InboundStatus::Posted, $resumed);
        $this->assertSame(1, ItemMessage::query()->count());
        $this->assertSame(InboundStatus::Posted, InboundEmail::query()->sole()->status);
    }

    public function test_participants_answer_from_list_viewer(): void
    {
        $participants = app(ListReplyParticipants::class);
        $subject = ListThreads::subject($this->item);

        $this->assertTrue($participants->isOwnerSide($subject, $this->owner->id));
        $this->assertTrue($participants->isOwnerSide($subject, $this->coOwner->id));
        $this->assertFalse($participants->isOwnerSide($subject, $this->guest->id));
        $this->assertSame('gwen@example.test', $participants->emailFor($this->guest->id));

        $this->guest->forceFill(['disabled_at' => now()])->save();
        $this->assertNull($participants->emailFor($this->guest->id));
    }

    public function test_the_follower_directory_reports_membership_mute_and_email_switch(): void
    {
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Mine']);
        app(PostMessage::class)->handle($this->otherGuest, $this->item, ['body' => 'Also']);
        app(PostMessage::class)->handle($this->owner, $this->item, ['body' => 'Hello']);
        app(SetItemMuted::class)->handle($this->otherGuest, $this->item, true);
        NotificationPreference::forUser($this->owner)->forceFill(['messages_email' => false])->save();
        $outsider = $this->person('Former Guest', 'former@example.test');
        ListMember::factory()->forUser($outsider)->guest()->create(['list_id' => $this->list->id, 'removed_at' => now()]);
        ItemFollower::follow($this->item, $outsider);

        $followers = collect(app(ListFollowerDirectory::class)->followersOf(ListThreads::subject($this->item)))->keyBy(fn (Follower $f) => $f->userId);

        $this->assertFalse($followers[$this->guest->id]->ownerSide);
        $this->assertTrue($followers[$this->guest->id]->wantsEmail);
        $this->assertTrue($followers[$this->otherGuest->id]->muted);
        $this->assertTrue($followers[$this->owner->id]->ownerSide);
        $this->assertFalse($followers[$this->owner->id]->wantsEmail);
        $this->assertFalse($followers[$outsider->id]->activeMember);
    }

    public function test_removing_a_member_revokes_their_reply_addresses_for_that_list_only(): void
    {
        $otherList = WishList::factory()->ownedBy($this->owner)->create();
        ListMember::factory()->forUser($this->guest)->guest()->create(['list_id' => $otherList->id]);
        $otherItem = Item::factory()->create(['list_id' => $otherList->id]);

        $addresses = app(ReplyAddress::class);
        $here = $addresses->issue(ListThreads::subject($this->item), $this->guest->id, Audience::Guests);
        $there = $addresses->issue(ListThreads::subject($otherItem), $this->guest->id, Audience::Guests);
        $someoneElse = $addresses->issue(ListThreads::subject($this->item), $this->otherGuest->id, Audience::Guests);

        app(RemoveMember::class)->handle($this->owner, ListMember::query()->where('list_id', $this->list->id)->where('user_id', $this->guest->id)->sole());

        $this->assertNotNull(ReplyToken::query()->findOrFail($here->tokenId)->revoked_at);
        $this->assertNull(ReplyToken::query()->findOrFail($there->tokenId)->revoked_at);
        $this->assertNull(ReplyToken::query()->findOrFail($someoneElse->tokenId)->revoked_at);
    }

    public function test_deleting_an_item_revokes_its_reply_addresses(): void
    {
        $addresses = app(ReplyAddress::class);
        $token = $addresses->issue(ListThreads::subject($this->item), $this->guest->id, Audience::Guests);
        $other = Item::factory()->create(['list_id' => $this->list->id]);
        $kept = $addresses->issue(ListThreads::subject($other), $this->guest->id, Audience::Guests);

        app(DeleteItem::class)->handle($this->owner, $this->item);

        $this->assertNotNull(ReplyToken::query()->findOrFail($token->tokenId)->revoked_at);
        $this->assertNull(ReplyToken::query()->findOrFail($kept->tokenId)->revoked_at);
    }

    public function test_the_held_reply_notice_goes_to_the_bound_address_and_is_rate_limited(): void
    {
        Mail::fake();
        $token = app(ReplyAddress::class)->issue(ListThreads::subject($this->item), $this->guest->id, Audience::Guests);
        $row = ReplyToken::query()->findOrFail($token->tokenId);
        $held = InboundEmail::query()->create([
            'source' => 'test', 'source_id' => 'held-1', 'from_address' => 'someone@forged.example.test',
            'status' => 'held', 'received_at' => now(),
        ]);

        for ($i = 0; $i < EmailHeldReplyNotifier::PER_RECIPIENT_PER_HOUR + 2; $i++) {
            app(EmailHeldReplyNotifier::class)->notify($held, $row, 'gwen@example.test');
        }

        Mail::assertQueuedCount(EmailHeldReplyNotifier::PER_RECIPIENT_PER_HOUR);
        Mail::assertQueued(HeldReplyMail::class, function (HeldReplyMail $mail): bool {
            return $mail->hasTo('gwen@example.test')
                && ! $mail->hasTo('someone@forged.example.test')
                && str_contains($mail->data->confirmUrl, 'signature=')
                && str_contains($mail->data->confirmUrl, 'expires=');
        });
    }

    private function reply(int $authorId, Audience $audience, string $body, string $messageId): AcceptedReply
    {
        return new AcceptedReply(ListThreads::subject($this->item), $authorId, $audience, $body, $messageId, 1, CarbonImmutable::now());
    }
}
