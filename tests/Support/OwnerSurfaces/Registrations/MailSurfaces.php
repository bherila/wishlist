<?php

namespace Tests\Support\OwnerSurfaces\Registrations;

use App\Mail\Data\EarlierMessage;
use App\Mail\Data\InvitationData;
use App\Mail\Data\ThreadMailRecipient;
use App\Mail\Data\ThreadMessageData;
use App\Mail\InvitationMail;
use App\Mail\ThreadMessageMail;
use App\Support\InboundMail\ReplySubject;
use App\Support\Mail\Audience;
use Carbon\CarbonImmutable;
use Tests\Support\OwnerSurfaces\CensusFixture as F;
use Tests\Support\OwnerSurfaces\OwnerSurface;
use Tests\Support\OwnerSurfaces\SurfaceRegistrations;

/**
 * The plain-data Mailables (docs/MAIL.md), each addressed to an owner of the census list.
 *
 * The thread-mail probe hands the mailable everything a careless caller could: a guest-only
 * detail and the guests-lane sentinel in its history. The mailable must strip both for an
 * owner-side recipient, in the rendered mail and in its view data alike.
 */
final class MailSurfaces implements SurfaceRegistrations
{
    public function surfaces(): array
    {
        return [
            'mail:App\Mail\ThreadMessageMail' => OwnerSurface::probe(fn (F $f) => new ThreadMessageMail(
                new ThreadMessageData(
                    subject: new ReplySubject('item', (string) $f->claimedItem->id),
                    audience: Audience::Everyone,
                    messageId: '01JCENSUSMESSAGE',
                    listTitle: $f->list->title,
                    ownerName: $f->owner->name,
                    itemName: $f->claimedItem->name,
                    authorName: $f->owner->name,
                    body: F::CANARY_ANSWER,
                    postedAt: CarbonImmutable::now(),
                    conversationUrl: 'https://app.example.test/items/census',
                    settingsUrl: 'https://app.example.test/settings',
                    itemDetail: 'about $40',
                    guestOnlyDetail: 'Claimed by Gwen Guest',
                    earlier: [
                        new EarlierMessage('Gwen Guest', F::GUESTS_SENTINEL.' I bought it', Audience::Guests),
                        new EarlierMessage('Gary Guest', F::CANARY_QUESTION, Audience::Everyone),
                    ],
                ),
                new ThreadMailRecipient($f->coOwner->email, $f->coOwner->name, true, 'r-abcdefghijklmnopqrstuvwxyz@reply.example.test', 'https://app.example.test/unsubscribe/census'),
            ), [F::CANARY_ITEM, F::CANARY_ANSWER, F::CANARY_QUESTION]),
            'mail:App\Mail\InvitationMail' => OwnerSurface::probe(fn (F $f) => new InvitationMail(new InvitationData(
                inviterName: $f->owner->name,
                inviteeEmail: $f->coOwner->email,
                listTitle: $f->list->title,
                occasionLabel: 'Wedding',
                listUrl: 'https://app.example.test/lists/census',
                itemCount: 3,
                note: 'Help me run this one.',
                inviteeIsOwner: true,
            )), ['Census list', 'Help me run this one.']),
        ];
    }
}
