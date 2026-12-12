<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ClaimerNotice;
use App\Domain\Lists\Events\ItemChangedAfterClaim;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Validation\AlreadyHaveRules;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\Item;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** items.delete and items.move_to_already_have: owners only, on an open list; a soft delete. Claimers get a `guests` system message. */
final class DeleteItem
{
    public function __construct(private readonly AddAlreadyHave $addAlreadyHave) {}

    /** @return array{id: string, deleted: true} */
    public function handle(User $actor, Item $item, bool $moveToAlreadyHave = false): array
    {
        ListViewer::forItem($actor, $item)->mustOwn();
        ListOpen::ensure($item->list);

        $changed = DB::transaction(function () use ($actor, $item, $moveToAlreadyHave): ?ItemChangedAfterClaim {
            if ($moveToAlreadyHave) {
                // Read the saved fields under lock so concurrent moves cannot copy the same item twice.
                $item = $item->list->items()->lockForUpdate()->findOrFail($item->id);
                $this->addAlreadyHave->handle($actor, $item->list, [
                    'name' => $item->name,
                    'url' => $item->url,
                    'notes' => $item->notes === null ? null : mb_substr($item->notes, 0, AlreadyHaveRules::NOTES_MAX),
                ]);
            }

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
