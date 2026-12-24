<?php

namespace Tests\Support\OwnerSurfaces\Registrations;

use App\Domain\Lists\Actions\AddGift;
use App\Domain\Lists\Actions\CreateItem;
use App\Domain\Lists\Actions\UpdateGift;
use App\Domain\Lists\Actions\UpdateItem;
use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\Events\MessagePosted;
use App\Domain\Lists\Invitations\ListLinks;
use App\Domain\Lists\Invitations\ProviderInvitationStatus;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Mail\ListThreads;
use App\Domain\Lists\Push\EventReminderPush;
use App\Domain\Lists\Push\InvitationPush;
use App\Domain\Lists\Push\NewItemsPush;
use App\Jobs\SendEventReminders;
use App\Listeners\Lists\SendInvitation;
use App\Listeners\Lists\SendMessageNotifications;
use App\Mail\Data\HeldReplyData;
use App\Mail\Data\NewItemsData;
use App\Mail\HeldReplyMail;
use App\Mail\NewItemsMail;
use App\Models\InboundEmail;
use App\Models\ItemMessage;
use App\Models\ListLink;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use App\Models\WishList;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\ReplyAddress;
use App\Support\Mail\Audience;
use BWH\Auth\Testing\FakeApplicationInviteLinks;
use Illuminate\Support\Facades\URL;
use Tests\Support\FakeModel;
use Tests\Support\OwnerSurfaces\CensusFixture as F;
use Tests\Support\OwnerSurfaces\OwnerInbox;
use Tests\Support\OwnerSurfaces\OwnerSurface;
use Tests\Support\OwnerSurfaces\SurfaceRegistrations;
use Tests\TestCase;

/**
 * The integration layer: links people follow from emails, the mail and push the domain events
 * send, each run for an owner of the census list.
 *
 * Listener, job and push probes replay the census list's events with mail faked and a push
 * device for everyone, and return only what reached the owners (OwnerInbox). The replayed
 * messages include the guests-lane sentinel and the claimer notice, so a listener that leaks
 * either to an owner fails here; the "Ask the owner" question is the canary that proves the
 * owner was reachable at all.
 */
final class WiringSurfaces implements SurfaceRegistrations
{
    public const CANARY_HELD = 'CANARY-HELD-REPLY';

    public function surfaces(): array
    {
        return [
            'route:mail.held-replies.show' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->get(self::heldReplyUrl($f)), [self::CANARY_HELD, F::CANARY_ITEM]),
            'route:mail.held-replies.confirm' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->post(self::heldReplyUrl($f)), [F::CANARY_ITEM]),
            'mail:App\Mail\HeldReplyMail' => OwnerSurface::probe(fn (F $f) => new HeldReplyMail(new HeldReplyData(
                recipientEmail: $f->owner->email,
                recipientName: $f->owner->name,
                itemName: $f->claimedItem->name,
                listTitle: $f->list->title,
                fromAddress: 'someone@forged.example.test',
                confirmUrl: 'https://app.example.test/mail/held-replies/1?signature=census',
                expiresLabel: 'December 7',
            )), [F::CANARY_ITEM, 'Census list']),
            'mail:App\Mail\NewItemsMail' => OwnerSurface::probe(fn (F $f) => new NewItemsMail(new NewItemsData(
                recipientEmail: $f->coOwner->email,
                recipientName: $f->coOwner->name,
                ownerName: $f->owner->name,
                listTitle: $f->list->title,
                itemNames: [$f->claimedItem->name, $f->partialItem->name],
                moreCount: 1,
                listUrl: 'https://app.example.test/lists/census',
                settingsUrl: 'https://app.example.test/settings',
            )), [F::CANARY_ITEM, 'Census list']),
            // The answer is a count of outcomes; the reply itself lands through PostMessage (probed).
            'route:inbound-mail.brevo' => OwnerSurface::probe(fn (F $f, TestCase $t) => self::brevoReply($f, $t)),
            'route:mail.unsubscribe.show' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->get(self::unsubscribeUrl($f)), [F::CANARY_ITEM]),
            'route:mail.unsubscribe' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->post(self::unsubscribeUrl($f)), [F::CANARY_ITEM]),
            'route:members.invitation.show' => OwnerSurface::probe(function (F $f, TestCase $t) {
                $f->pendingMember->forceFill([
                    'provider_invitation_id' => 7,
                    'provider_invitation_link' => 'https://identity.example.test/invitations/census-link',
                    'provider_invitation_actor_id' => $f->owner->id,
                    'provider_invitation_status' => ProviderInvitationStatus::Sent,
                ])->save();

                return $t->actingAs($f->owner)->getJson('/lists/'.$f->list->id.'/members/'.$f->pendingMember->id.'/invitation');
            }, ['pending_signup', 'census-link']),
            'route:lists.links.index' => OwnerSurface::probe(function (F $f, TestCase $t) {
                self::link($f);

                return $t->actingAs($f->owner)->getJson('/lists/'.$f->list->id.'/links');
            }, ['For Aunt Census']),
            'route:lists.links.store' => OwnerSurface::probe(function (F $f, TestCase $t) {
                self::linkProvider($f);

                return $t->actingAs($f->owner)->postJson('/lists/'.$f->list->id.'/links', ['label' => 'For Aunt Census']);
            }, ['For Aunt Census']),
            'route:lists.links.destroy' => OwnerSurface::exempt('Cancels a link the owner can see; answers with no content.'),
            'route:join' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->actingAs($f->owner)->get('/join/'.self::link($f)->code)),
            'route:join.store' => OwnerSurface::probe(fn (F $f, TestCase $t) => $t->actingAs($f->owner)->post('/join/'.self::link($f)->code)),

            'listener:App\Listeners\Lists\SendMessageNotifications' => OwnerSurface::probe(fn (F $f) => self::replayMessages($f), [F::CANARY_QUESTION]),
            'push:App\Domain\Lists\Push\MessagePush' => OwnerSurface::probe(fn (F $f) => self::replayMessages($f)['push'], [F::CANARY_QUESTION]),
            'listener:App\Listeners\Lists\SendInvitation' => OwnerSurface::probe(fn (F $f) => self::inviteCoOwner($f), ['Census list', 'Help me run this one.']),
            'push:App\Domain\Lists\Push\InvitationPush' => OwnerSurface::probe(fn (F $f) => [
                (new InvitationPush($f->list, $f->owner))->toPushMessage()->toPayload(),
                self::inviteCoOwner($f)['push'],
            ], ['Census list']),
            'listener:App\Listeners\Lists\QueueNewItemsAnnouncement' => OwnerSurface::probe(fn (F $f) => self::addItem($f)),
            'job:App\Jobs\AnnounceNewItems' => OwnerSurface::probe(fn (F $f) => self::addItem($f)),
            'push:App\Domain\Lists\Push\NewItemsPush' => OwnerSurface::probe(fn (F $f) => [
                (new NewItemsPush($f->list, [$f->claimedItem, $f->partialItem]))->toPushMessage()->toPayload(),
                self::addItem($f)['push'],
            ], [F::CANARY_ITEM]),
            // The week-before reminder: an owner's copy of the mail and push has list fields only,
            // and the daily job, with every owner's reminders on, sends owners nothing at all.
            'mail:App\Mail\EventReminderMail' => OwnerSurface::probe(fn (F $f) => SendEventReminders::mailFor(ListViewer::for($f->owner, self::weekOut($f))), ['Census list']),
            'push:App\Domain\Lists\Push\EventReminderPush' => OwnerSurface::probe(fn (F $f) => [
                (new EventReminderPush(ListViewer::for($f->coOwner, self::weekOut($f))))->toPushMessage()->toPayload(),
                self::remind($f)['push'],
            ], ['Census list']),
            'job:App\Jobs\SendEventReminders' => OwnerSurface::probe(fn (F $f) => self::remind($f)),
            'listener:App\Listeners\Lists\RevokeRemovedMemberReplyTokens' => OwnerSurface::exempt('Revokes a removed member\'s reply tokens; sends and returns nothing.'),
            'listener:App\Listeners\Lists\RevokeProviderInvitation' => OwnerSurface::exempt('Revokes a pending invitation at the identity provider and drops the stored link; sends and returns nothing.'),
            'listener:App\Listeners\UpdateLastLoginDate' => OwnerSurface::exempt('Stamps the signed-in user\'s own last_login_at; sends nothing.'),
            // The duplicate check finds the census item is Gwen's other gift: it writes a guests-only
            // match and sends nothing to anyone.
            'job:App\Jobs\CheckGiftAgainstOwned' => OwnerSurface::probe(fn (F $f) => OwnerInbox::capture($f, function () use ($f): void {
                FakeModel::answers([['entry_id' => $f->alreadyHave->id]]);
                app(UpdateGift::class)->handle($f->guest, $f->gift, ['notes' => F::GIFT_SENTINEL]);
            })),
            'job:App\Jobs\CheckItemAgainstGifts' => OwnerSurface::probe(fn (F $f) => OwnerInbox::capture($f, function () use ($f): void {
                FakeModel::answers([['gift_id' => $f->gift->id, 'reason' => F::GIFT_SENTINEL.' is this item']]);
                app(UpdateItem::class)->handle($f->owner, $f->partialItem, ['notes' => 'Any colour']);
            })),
            'job:App\Jobs\NotifyRecordedGuest' => OwnerSurface::probe(fn (F $f) => OwnerInbox::capture($f, function () use ($f): void {
                app(AddGift::class)->handle($f->otherGuest, $f->list, ['name' => F::GIFT_SENTINEL, 'on_behalf_of' => $f->guestMember->id]);
            })),
            'mail:App\Mail\GuestRecordingMail' => OwnerSurface::exempt('Generic review link sent only by NotifyRecordedGuest after rechecking active guest membership, probed above.'),
            'job:App\Jobs\DeliverPush' => OwnerSurface::exempt('Delivers one payload, already built and audience-checked by a push:* surface probed here and asked about again on delivery, to one device.'),
        ];
    }

    /**
     * Every message on the census list notified again: the guests-lane sentinel, the claimer
     * notice, the question to the owner and the owner's answer.
     *
     * @return array{mail: list<string>, push: list<array<string, mixed>>}
     */
    private static function replayMessages(F $f): array
    {
        return OwnerInbox::capture($f, function () use ($f): void {
            $messages = ItemMessage::query()->whereIn('item_id', $f->list->items()->withTrashed()->pluck('id'))->orderBy('id')->get();
            foreach ($messages as $message) {
                app(SendMessageNotifications::class)->handle(new MessagePosted($message));
            }
        });
    }

    /** @return array{mail: list<string>, push: list<array<string, mixed>>} */
    private static function inviteCoOwner(F $f): array
    {
        return OwnerInbox::capture($f, function () use ($f): void {
            $member = ListMember::query()->where('list_id', $f->list->id)->where('user_id', $f->coOwner->id)->sole();
            $member->forceFill(['joined_at' => null])->save();
            app(SendInvitation::class)->handle(new InvitationRequested($member, $f->list, $f->owner, false, 'Help me run this one.'));
        });
    }

    /**
     * Owners who switched on every new-item notification add an item: they hear nothing.
     *
     * @return array{mail: list<string>, push: list<array<string, mixed>>}
     */
    private static function addItem(F $f): array
    {
        return OwnerInbox::capture($f, function () use ($f): void {
            foreach ([$f->owner, $f->coOwner] as $owner) {
                NotificationPreference::forUser($owner)->forceFill(['new_items_email' => true, 'new_items_push' => true])->save();
            }
            app(CreateItem::class)->handle($f->owner, $f->list, ['name' => 'Census kettle']);
        });
    }

    /** The census list, dated a week from today. */
    private static function weekOut(F $f): WishList
    {
        $f->list->forceFill(['event_date' => today()->addDays(SendEventReminders::DAYS_AHEAD)])->save();

        return $f->list->refresh();
    }

    /**
     * The daily reminder run for the census list, with every owner's reminders on.
     *
     * @return array{mail: list<string>, push: list<array<string, mixed>>}
     */
    private static function remind(F $f): array
    {
        self::weekOut($f);

        return OwnerInbox::capture($f, function () use ($f): void {
            foreach ([$f->owner, $f->coOwner] as $owner) {
                NotificationPreference::forUser($owner)->forceFill(['reminders_email' => true, 'reminders_push' => true])->save();
            }
            app()->call([new SendEventReminders, 'handle']);
        });
    }

    private static function unsubscribeUrl(F $f): string
    {
        return URL::signedRoute('mail.unsubscribe.show', ['item' => $f->claimedItem->id, 'user' => $f->owner->id], absolute: false);
    }

    /** The owner answers a thread email, delivered by Brevo's inbound webhook. */
    private static function brevoReply(F $f, TestCase $t): mixed
    {
        config(['inbound-mail.reply_domain' => 'reply.example.test', 'inbound-mail.trusted_authserv_id' => null, 'inbound-mail.brevo.token' => 'census-brevo-token']);
        $issued = app(ReplyAddress::class)->issue(ListThreads::subject($f->claimedItem), $f->owner->id, Audience::Everyone);

        return $t->postJson('/api/inbound-mail/brevo', ['items' => [[
            'Uuid' => ['census-brevo'],
            'MessageId' => '<census-brevo@example.test>',
            'From' => ['Name' => null, 'Address' => (string) $f->owner->email],
            'To' => [['Name' => null, 'Address' => $issued->address]],
            'Recipients' => [$issued->address],
            'Subject' => 'Re: teapot',
            'RawTextBody' => 'Thanks, everyone.',
        ]]], ['Authorization' => 'Bearer census-brevo-token'])->assertOk()->assertJsonPath('statuses.posted', 1);
    }

    /** A reply the owner "sent" from another address, held for them to confirm. */
    private static function heldReplyUrl(F $f): string
    {
        config(['inbound-mail.reply_domain' => 'reply.example.test', 'inbound-mail.trusted_authserv_id' => null]);
        $issued = app(ReplyAddress::class)->issue(ListThreads::subject($f->claimedItem), $f->owner->id, Audience::Everyone);
        $raw = "From: someone@forged.example.test\r\nTo: r-{$issued->token}@reply.example.test\r\n"
            ."Message-ID: <census-held@forged.example.test>\r\nSubject: Re: teapot\r\nContent-Type: text/plain\r\n\r\n".self::CANARY_HELD."\r\n";
        app(InboundPipeline::class)->process(new InboundMessage('census', 'held', $raw));

        return URL::temporarySignedRoute('mail.held-replies.show', now()->addDay(), ['inboundEmail' => InboundEmail::query()->where('source', 'census')->value('id')], absolute: false);
    }

    private static function link(F $f): ListLink
    {
        self::linkProvider($f);

        return app(ListLinks::class)->make($f->owner, $f->list, 'For Aunt Census');
    }

    /** The owner asks by their provider subject, which has only letters and digits. */
    private static function linkProvider(F $f): void
    {
        $f->owner->forceFill(['oauth_subject' => 'sub'.$f->owner->id])->save();
        FakeApplicationInviteLinks::swap(app());
    }
}
