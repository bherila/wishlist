<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\AlreadyHave;
use App\Models\User;

/** already_have.delete: owners only, on an open list. */
final class RemoveAlreadyHave
{
    /** @return array{id: string, removed: true} */
    public function handle(User $actor, AlreadyHave $entry): array
    {
        ListViewer::for($actor, $entry->list)->mustOwn();
        ListOpen::ensure($entry->list);
        $entry->delete();

        return ['id' => $entry->id, 'removed' => true];
    }
}
