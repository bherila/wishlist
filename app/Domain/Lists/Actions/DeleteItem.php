<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ClaimerNotice;
use App\Domain\Lists\Events\ItemChangedAfterClaim;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\Item;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** items.delete: owners only, on an open list; a soft delete. Claimers get a `guests` system message. */
final class DeleteItem
{
    /** @return array{id: string, deleted: true} */
    public function handle(User $actor, Item $item): array
    {
        ListViewer::forItem($actor, $item)->mustOwn();
        ListOpen::ensure($item->list);

        $changed = DB::transaction(function () use ($actor, $item): ?ItemChangedAfterClaim {
            $item->delete();
            ListEvent::record(ListEventType::ItemDeleted, $item->list_id, $actor, $item->id);

            return ClaimerNotice::post($item, $actor, ItemChangedAfterClaim::DELETED);
        });

        if ($changed !== null) {
            ClaimerNotice::dispatch($changed);
        }

        return ['id' => $item->id, 'deleted' => true];
    }
}
