<?php

namespace App\Support\InboundMail;

enum SenderVerdict: string
{
    case Accept = 'accept';
    case HoldFromMismatch = 'from_mismatch';
    case HoldUnauthenticated = 'unauthenticated';
    case RecipientGone = 'recipient_gone';
}
