<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\Emails;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\Projections\Projections;
use App\Domain\Lists\Validation\ListRules;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Support\Facades\DB;

/** lists.create: the creator becomes the list's first owner member. Returns the owner projection. */
final class CreateList
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function handle(User $actor, array $input): array
    {
        $data = ListRules::validate($input, partial: false);

        $list = DB::transaction(function () use ($actor, $data): WishList {
            $list = WishList::query()->create($data);
            ListMember::query()->create([
                'list_id' => $list->id,
                'user_id' => $actor->id,
                'email' => Emails::normalize($actor->email),
                'role' => MemberRole::Owner,
                'invited_by_id' => $actor->id,
                'invited_at' => now(),
                'joined_at' => now(),
            ]);

            return $list;
        });

        return Projections::for(ListViewer::for($actor, $list))->list();
    }
}
