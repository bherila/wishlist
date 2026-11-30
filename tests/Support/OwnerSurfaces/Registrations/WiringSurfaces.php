<?php

namespace Tests\Support\OwnerSurfaces\Registrations;

use App\Domain\Lists\Invitations\ProviderInvitationStatus;
use App\Domain\Lists\Mail\ListThreads;
use App\Mail\Data\HeldReplyData;
use App\Mail\Data\NewItemsData;
use App\Mail\HeldReplyMail;
use App\Mail\NewItemsMail;
use App\Models\InboundEmail;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\ReplyAddress;
use App\Support\Mail\Audience;
use Illuminate\Support\Facades\URL;
use Tests\Support\OwnerSurfaces\CensusFixture as F;
use Tests\Support\OwnerSurfaces\OwnerSurface;
use Tests\Support\OwnerSurfaces\SurfaceRegistrations;
use Tests\TestCase;

/**
 * The integration layer: links people follow from emails, the mail and push the domain events
 * send, each run for an owner of the census list.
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
        ];
    }

    private static function unsubscribeUrl(F $f): string
    {
        return URL::signedRoute('mail.unsubscribe.show', ['item' => $f->claimedItem->id, 'user' => $f->owner->id]);
    }

    /** A reply the owner "sent" from another address, held for them to confirm. */
    private static function heldReplyUrl(F $f): string
    {
        config(['inbound-mail.reply_domain' => 'reply.example.test', 'inbound-mail.trusted_authserv_id' => null]);
        $issued = app(ReplyAddress::class)->issue(ListThreads::subject($f->claimedItem), $f->owner->id, Audience::Everyone);
        $raw = "From: someone@forged.example.test\r\nTo: r-{$issued->token}@reply.example.test\r\n"
            ."Message-ID: <census-held@forged.example.test>\r\nSubject: Re: teapot\r\nContent-Type: text/plain\r\n\r\n".self::CANARY_HELD."\r\n";
        app(InboundPipeline::class)->process(new InboundMessage('census', 'held', $raw));

        return URL::temporarySignedRoute('mail.held-replies.show', now()->addDay(), ['inboundEmail' => InboundEmail::query()->where('source', 'census')->value('id')]);
    }
}
