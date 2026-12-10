<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\OwnerProjection;
use App\Domain\Lists\Validation\AlreadyHaveRules;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\AlreadyHave;
use App\Models\User;

/** already_have.update: owners only, on an open list. Send only the fields to change. */
final class UpdateAlreadyHave
{
    /**
     * @param  array<string, mixed>  $input  name?, url?, notes?
     * @return array<string, mixed>
     */
    public function handle(User $actor, AlreadyHave $entry, array $input): array
    {
        ListViewer::for($actor, $entry->list)->mustOwn();
        ListOpen::ensure($entry->list);
        $entry->fill(AlreadyHaveRules::validate($input, partial: true))->save();

        return OwnerProjection::alreadyHave($entry);
    }
}
