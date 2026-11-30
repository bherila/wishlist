<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\Item;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * items.reorder: owners only, on an open list. `item_ids` must be exactly the list's items, in the new order.
 * Returns the owner projection of the list.
 */
final class ReorderItems
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(User $actor, WishList $list, array $input): array
    {
        $viewer = ListViewer::for($actor, $list)->mustOwn();
        ListOpen::ensure($list);
        $data = Validator::make($input, [
            'item_ids' => 'required|array|max:2000',
            'item_ids.*' => 'required|string|distinct|max:26',
        ])->validate();

        /** @var list<string> $ids */
        $ids = array_values($data['item_ids']);
        $current = $list->items()->pluck('id')->all();
        sort($current);
        $given = $ids;
        sort($given);
        if ($current !== $given) {
            throw ValidationException::withMessages(['item_ids' => 'Give every item on the list exactly once.']);
        }

        DB::transaction(function () use ($ids): void {
            foreach ($ids as $position => $id) {
                Item::query()->whereKey($id)->update(['position' => $position + 1]);
            }
        });

        return Projections::for($viewer)->list();
    }
}
