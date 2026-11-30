<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Models\User;
use App\Models\WishList;

/** members.list: any member. Addresses are shown to owners (and to each member for themself). */
final class ListMembers
{
    /** @return array<int, array<string, mixed>> */
    public function handle(User $actor, WishList $list): array
    {
        return Projections::for(ListViewer::for($actor, $list)->mustSee())->members();
    }
}
