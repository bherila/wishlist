<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\DuplicateCheck\DuplicateCheck;
use App\Domain\Lists\Events\ItemAdded;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Domain\Lists\Validation\ItemRules;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\Item;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Support\Facades\DB;

/** items.create: owners only; the item goes last. Returns the owner item projection. */
final class CreateItem
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(User $actor, WishList $list, array $input): array
    {
        $viewer = ListViewer::for($actor, $list)->mustOwn();
        ListOpen::ensure($list);
        $data = ItemRules::validate($input, partial: false);

        $item = DB::transaction(function () use ($list, $data): Item {
            $item = new Item($data);
            $item->list_id = $list->id;
            $item->position = ((int) $list->items()->withTrashed()->max('position')) + 1;
            $item->save();

            return $item;
        });

        ItemAdded::dispatch($item, $actor);
        DuplicateCheck::queue($item);

        return Projections::for($viewer)->item($item);
    }
}
