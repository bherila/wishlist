<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Models\Item;
use App\Models\User;

/** messages.list: the item's thread as the viewer may see it (owners: `everyone` only). */
final class ListMessages
{
    /** @return array<int, array<string, mixed>> */
    public function handle(User $actor, Item $item): array
    {
        $viewer = ListViewer::forItem($actor, $item)->mustSee();

        return Projections::for($viewer)->messages($item);
    }
}
