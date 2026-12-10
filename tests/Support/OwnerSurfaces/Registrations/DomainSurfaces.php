<?php

namespace Tests\Support\OwnerSurfaces\Registrations;

use App\Domain\Lists\Actions\AddAlreadyHave;
use App\Domain\Lists\Actions\AddGift;
use App\Domain\Lists\Actions\ApplyPendingInvitations;
use App\Domain\Lists\Actions\ArchiveList;
use App\Domain\Lists\Actions\ChangeMemberRole;
use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\CreateItem;
use App\Domain\Lists\Actions\CreateList;
use App\Domain\Lists\Actions\DeleteItem;
use App\Domain\Lists\Actions\DismissGiftMatch;
use App\Domain\Lists\Actions\InviteMember;
use App\Domain\Lists\Actions\InviteMembers;
use App\Domain\Lists\Actions\LinkGift;
use App\Domain\Lists\Actions\ListLists;
use App\Domain\Lists\Actions\ListMembers;
use App\Domain\Lists\Actions\ListMessages;
use App\Domain\Lists\Actions\MarkClaimDone;
use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\Actions\ProposeGiftMatch;
use App\Domain\Lists\Actions\ReleaseClaim;
use App\Domain\Lists\Actions\RemoveAlreadyHave;
use App\Domain\Lists\Actions\RemoveGift;
use App\Domain\Lists\Actions\RemoveMember;
use App\Domain\Lists\Actions\ReorderItems;
use App\Domain\Lists\Actions\ResendInvitation;
use App\Domain\Lists\Actions\SetItemMuted;
use App\Domain\Lists\Actions\ShowList;
use App\Domain\Lists\Actions\SuggestInvitees;
use App\Domain\Lists\Actions\SuggestItemDetails;
use App\Domain\Lists\Actions\UpdateAlreadyHave;
use App\Domain\Lists\Actions\UpdateGift;
use App\Domain\Lists\Actions\UpdateItem;
use App\Domain\Lists\Actions\UpdateList;
use App\Domain\Lists\Projections\Projections;
use Tests\Support\OwnerSurfaces\CensusFixture as F;
use Tests\Support\OwnerSurfaces\OwnerSurface;
use Tests\Support\OwnerSurfaces\SurfaceRegistrations;

/** Every domain Action and projection method, run as an owner of the census list. */
final class DomainSurfaces implements SurfaceRegistrations
{
    public function surfaces(): array
    {
        return [
            'action:CreateList' => OwnerSurface::probe(fn (F $f) => app(CreateList::class)->handle($f->owner, ['title' => 'Another', 'occasion' => 'birthday'])),
            'action:UpdateList' => OwnerSurface::probe(fn (F $f) => app(UpdateList::class)->handle($f->owner, $f->list, ['title' => 'Renamed']), [F::CANARY_ITEM]),
            'action:ArchiveList' => OwnerSurface::probe(fn (F $f) => app(ArchiveList::class)->handle($f->owner, $f->list), [F::CANARY_ITEM]),
            'action:ShowList' => OwnerSurface::probe(fn (F $f) => app(ShowList::class)->handle($f->owner, $f->list), [F::CANARY_ITEM, 'Place setting', 'Mug set']),
            'action:ListLists' => OwnerSurface::probe(fn (F $f) => app(ListLists::class)->handle($f->owner, true), ['Census list']),
            'action:CreateItem' => OwnerSurface::probe(fn (F $f) => app(CreateItem::class)->handle($f->owner, $f->list, ['name' => 'New thing'])),
            'action:UpdateItem' => OwnerSurface::probe(fn (F $f) => app(UpdateItem::class)->handle($f->owner, $f->claimedItem, ['name' => 'Renamed teapot', 'quantity' => 2]), ['Renamed teapot']),
            'action:SuggestItemDetails' => OwnerSurface::probe(fn (F $f) => app(SuggestItemDetails::class)->handle($f->owner)),
            'action:DeleteItem' => OwnerSurface::probe(fn (F $f) => app(DeleteItem::class)->handle($f->owner, $f->claimedItem)),
            'action:AddAlreadyHave' => OwnerSurface::probe(fn (F $f) => app(AddAlreadyHave::class)->handle($f->owner, $f->list, ['name' => 'Waffle iron']), ['Waffle iron']),
            'action:UpdateAlreadyHave' => OwnerSurface::probe(fn (F $f) => app(UpdateAlreadyHave::class)->handle($f->owner, $f->alreadyHave, ['notes' => 'Red one']), ['Census stand mixer']),
            'action:RemoveAlreadyHave' => OwnerSurface::probe(fn (F $f) => app(RemoveAlreadyHave::class)->handle($f->owner, $f->alreadyHave)),
            'action:ReorderItems' => OwnerSurface::probe(fn (F $f) => app(ReorderItems::class)->handle($f->owner, $f->list, ['item_ids' => [$f->overClaimedItem->id, $f->plainItem->id, $f->partialItem->id, $f->claimedItem->id]]), [F::CANARY_ITEM]),
            'action:ClaimItem' => OwnerSurface::refused(fn (F $f) => app(ClaimItem::class)->handle($f->owner, $f->plainItem), 'Claims are for guests; an owner gets a 403.'),
            'action:MarkClaimDone' => OwnerSurface::refused(fn (F $f) => app(MarkClaimDone::class)->handle($f->owner, $f->claimedItem, true), 'Claims are for guests; an owner gets a 403.'),
            'action:AddGift' => OwnerSurface::refused(fn (F $f) => app(AddGift::class)->handle($f->owner, $f->list, ['name' => 'Rain boots']), 'Other gifts are for guests; an owner gets a 403.'),
            'action:UpdateGift' => OwnerSurface::refused(fn (F $f) => app(UpdateGift::class)->handle($f->owner, $f->gift, ['notes' => 'Navy']), 'Other gifts are for guests; an owner gets a 403.'),
            'action:RemoveGift' => OwnerSurface::refused(fn (F $f) => app(RemoveGift::class)->handle($f->owner, $f->gift), 'Other gifts are for guests; an owner gets a 403.'),
            'action:ProposeGiftMatch' => OwnerSurface::refused(fn (F $f) => app(ProposeGiftMatch::class)->handle($f->owner, $f->gift, ['item' => $f->partialItem->id]), 'Other gifts are for guests; an owner gets a 403.'),
            'action:DismissGiftMatch' => OwnerSurface::refused(fn (F $f) => app(DismissGiftMatch::class)->handle($f->owner, $f->match), 'Other gifts are for guests; an owner gets a 403.'),
            'action:LinkGift' => OwnerSurface::refused(fn (F $f) => app(LinkGift::class)->handle($f->owner, $f->gift, ['item' => $f->plainItem->id]), 'Other gifts are for guests; an owner gets a 403.'),
            'action:ReleaseClaim' => OwnerSurface::refused(fn (F $f) => app(ReleaseClaim::class)->handle($f->owner, $f->claimedItem), 'Claims are for guests; an owner gets a 403.'),
            'action:PostMessage' => OwnerSurface::probe(fn (F $f) => app(PostMessage::class)->handle($f->owner, $f->claimedItem, ['body' => 'Owner reply', 'audience' => 'guests']), ['everyone']),
            'action:ListMessages' => OwnerSurface::probe(fn (F $f) => app(ListMessages::class)->handle($f->owner, $f->claimedItem), [F::CANARY_QUESTION, F::CANARY_ANSWER]),
            'action:SetItemMuted' => OwnerSurface::probe(fn (F $f) => app(SetItemMuted::class)->handle($f->owner, $f->claimedItem, true)),
            'action:InviteMembers' => OwnerSurface::probe(fn (F $f) => app(InviteMembers::class)->handle($f->owner, $f->list, ['new@example.test', 'gwen@example.test'], null), ['new@example.test']),
            'action:InviteMember' => OwnerSurface::probe(fn (F $f) => app(InviteMember::class)->handle($f->owner, $f->list, ['email' => 'new@example.test']), ['new@example.test']),
            'action:ResendInvitation' => OwnerSurface::probe(fn (F $f) => app(ResendInvitation::class)->handle($f->owner, $f->pendingMember), ['pending@example.test']),
            'action:ChangeMemberRole' => OwnerSurface::probe(fn (F $f) => app(ChangeMemberRole::class)->handle($f->owner, $f->guestMember, ['role' => 'owner']), ['Gwen Guest']),
            'action:RemoveMember' => OwnerSurface::probe(fn (F $f) => app(RemoveMember::class)->handle($f->owner, $f->guestMember)),
            'action:ListMembers' => OwnerSurface::probe(fn (F $f) => app(ListMembers::class)->handle($f->owner, $f->list), ['Gwen Guest', 'pending@example.test']),
            'action:SuggestInvitees' => OwnerSurface::probe(fn (F $f) => app(SuggestInvitees::class)->handle($f->owner, $f->list, ['query' => ''])),
            'action:ApplyPendingInvitations' => OwnerSurface::probe(fn (F $f) => app(ApplyPendingInvitations::class)->handle($f->owner, 'pending@example.test')),

            'projection:wishList' => OwnerSurface::exempt('Returns the WishList model to the caller, which is server-side only and never serialized.'),
            'projection:list' => OwnerSurface::probe(fn (F $f) => Projections::for($f->ownerViewer())->list(), [F::CANARY_ITEM]),
            'projection:card' => OwnerSurface::probe(fn (F $f) => Projections::for($f->ownerViewer())->card(), ['Census list']),
            'projection:item' => OwnerSurface::probe(fn (F $f) => [
                Projections::for($f->ownerViewer())->item($f->claimedItem),
                Projections::for($f->ownerViewer())->item($f->partialItem),
                Projections::for($f->ownerViewer())->item($f->overClaimedItem),
            ], [F::CANARY_ITEM, 'Mug set']),
            'projection:messages' => OwnerSurface::probe(fn (F $f) => Projections::for($f->ownerViewer())->messages($f->claimedItem), [F::CANARY_QUESTION, F::CANARY_ANSWER]),
            'projection:message' => OwnerSurface::refused(fn (F $f) => Projections::for($f->ownerViewer())->message($f->guestsMessage), 'Projecting a guests-audience message for an owner throws.'),
            'projection:members' => OwnerSurface::probe(fn (F $f) => Projections::for($f->ownerViewer())->members(), ['Gwen Guest']),
            'projection:member' => OwnerSurface::probe(fn (F $f) => Projections::for($f->ownerViewer())->member($f->guestMember), ['Gwen Guest']),
        ];
    }
}
