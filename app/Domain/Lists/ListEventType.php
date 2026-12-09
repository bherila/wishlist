<?php

namespace App\Domain\Lists;

/** The kinds of row in the append-only list_events audit. Never exposed to owners. */
enum ListEventType: string
{
    case AdminSetup = 'admin_setup';
    case Claimed = 'claimed';
    case ClaimChanged = 'claim_changed';
    case Released = 'released';
    case ClaimDone = 'claim_done';
    case ClaimUndone = 'claim_undone';
    case GiftAdded = 'gift_added';
    case GiftEdited = 'gift_edited';
    case GiftRemoved = 'gift_removed';
    case GiftMatchProposed = 'gift_match_proposed';
    case GiftMatchDismissed = 'gift_match_dismissed';
    case GiftLinked = 'gift_linked';
    case ItemEdited = 'item_edited';
    case ItemDeleted = 'item_deleted';
    case MemberInvited = 'member_invited';
    case InvitationResent = 'invitation_resent';
    case MemberRemoved = 'member_removed';
    case MemberJoined = 'member_joined';
    case MemberRoleChanged = 'member_role_changed';
}
