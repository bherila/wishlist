<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Models\User;
use App\Models\WishList;

/**
 * lists.archive: owners only. `$archived = false` restores it. An archived list stays readable
 * but takes no new items, edits or claims.
 */
final class ArchiveList
{
    /** @return array<string, mixed> */
    public function handle(User $actor, WishList $list, bool $archived = true): array
    {
        $viewer = ListViewer::for($actor, $list)->mustOwn();

        $list->archived_at = $archived ? ($list->archived_at ?? now()) : null;
        $list->save();

        return Projections::for($viewer)->list();
    }
}
