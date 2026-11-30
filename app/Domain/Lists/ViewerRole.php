<?php

namespace App\Domain\Lists;

/** What a user is to a list, as ListViewer decides it. `None` must answer 404, never 403. */
enum ViewerRole: string
{
    case Owner = 'owner';
    case Guest = 'guest';
    case None = 'none';
}
