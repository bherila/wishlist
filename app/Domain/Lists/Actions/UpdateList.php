<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Domain\Lists\Validation\ListRules;
use App\Models\User;
use App\Models\WishList;

/** lists.update: owners only. Returns the owner projection. */
final class UpdateList
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(User $actor, WishList $list, array $input): array
    {
        $viewer = ListViewer::for($actor, $list)->mustOwn();
        $data = ListRules::validate($input, partial: true);

        $list->fill($data)->save();

        return Projections::for($viewer)->list();
    }
}
