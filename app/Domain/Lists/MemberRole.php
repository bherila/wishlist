<?php

namespace App\Domain\Lists;

/** A member's role on one list. Every owner-role member is owner-side, and blind to claims. */
enum MemberRole: string
{
    case Owner = 'owner';
    case Guest = 'guest';
}
