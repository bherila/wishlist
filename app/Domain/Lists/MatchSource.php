<?php

namespace App\Domain\Lists;

/** Who proposed a gift match: the server's duplicate check, or a guest (or their agent). */
enum MatchSource: string
{
    case Check = 'check';
    case Guest = 'guest';
}
