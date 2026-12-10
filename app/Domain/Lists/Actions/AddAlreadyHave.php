<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\OwnerProjection;
use App\Domain\Lists\Validation\AlreadyHaveRules;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\AlreadyHave;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * already_have.create: owners only, on an open list. Records something the owners already have,
 * so guests do not buy it again. Returns the entry.
 */
final class AddAlreadyHave
{
    /**
     * @param  array<string, mixed>  $input  name, url?, notes?
     * @return array<string, mixed>
     */
    public function handle(User $actor, WishList $list, array $input): array
    {
        ListViewer::for($actor, $list)->mustOwn();
        ListOpen::ensure($list);
        $data = AlreadyHaveRules::validate($input, partial: false);

        $entry = DB::transaction(function () use ($list, $data): AlreadyHave {
            // Hold the list row so two adds at once cannot both pass the cap.
            WishList::query()->whereKey($list->id)->lockForUpdate()->first();
            if ($list->alreadyHave()->count() >= AlreadyHaveRules::MAX_PER_LIST) {
                throw ValidationException::withMessages(['name' => 'A list can hold at most '.AlreadyHaveRules::MAX_PER_LIST.' things you already have.']);
            }

            return AlreadyHave::query()->create(['list_id' => $list->id, ...$data]);
        });

        return OwnerProjection::alreadyHave($entry);
    }
}
