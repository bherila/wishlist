<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ClaimerNotice;
use App\Domain\Lists\DuplicateCheck\DuplicateCheck;
use App\Domain\Lists\Events\ItemChangedAfterClaim;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Domain\Lists\Validation\ItemRules;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\Item;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * items.update: owners only. To the owner an edit looks the same whether or not the item was
 * claimed; claimers get a `guests` system message (ClaimerNotice).
 */
final class UpdateItem
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(User $actor, Item $item, array $input): array
    {
        $viewer = ListViewer::forItem($actor, $item)->mustOwn();
        ListOpen::ensure($item->list);
        $data = ItemRules::validate($input, partial: true);

        $fields = [];
        $changed = DB::transaction(function () use ($actor, $item, $data, &$fields): ?ItemChangedAfterClaim {
            Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $item->refresh();
            $wasPurchased = $item->amount_paid_cents !== null;
            $item->fill($data);
            if ($item->amount_paid_cents === null) {
                $item->purchase_notes = null;
            }
            if (! $item->isDirty()) {
                return null;
            }
            $fields = array_keys($item->getDirty());
            $item->save();
            if ($wasPurchased !== ($item->amount_paid_cents !== null)) {
                // Buying and handing over are different milestones. Keep the reservations.
                $item->claims()->update(['done_at' => null, 'reimbursed' => false]);
                $item->unsetRelation('claims');
            } elseif ($wasPurchased && $item->wasChanged(['amount_paid_cents', 'currency'])) {
                $item->claims()->update(['reimbursed' => false]);
            }
            ListEvent::record(ListEventType::ItemEdited, $item->list_id, $actor, $item->id, data: ['fields' => $fields]);

            return ClaimerNotice::post($item, $actor, ItemChangedAfterClaim::UPDATED);
        });

        if ($changed !== null) {
            ClaimerNotice::dispatch($changed);
        }
        if (array_intersect($fields, ['name', 'notes', 'url', 'options', 'amount_paid_cents']) !== []) {
            DuplicateCheck::queue($item);
        }

        return Projections::for($viewer)->item($item);
    }
}
