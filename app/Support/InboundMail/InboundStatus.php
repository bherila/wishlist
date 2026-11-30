<?php

namespace App\Support\InboundMail;

/** What the inbound pipeline did with one message (`inbound_emails.status`). */
enum InboundStatus: string
{
    case Processing = 'processing';
    case Posted = 'posted';
    case Duplicate = 'duplicate';
    case DroppedAutomated = 'dropped_automated';
    case DroppedNoToken = 'dropped_no_token';
    case DroppedInvalidToken = 'dropped_invalid_token';
    case DroppedEmpty = 'dropped_empty';
    case DroppedTooLarge = 'dropped_too_large';
    case Held = 'held';
    case HeldExpired = 'held_expired';
    case Failed = 'failed';
}
