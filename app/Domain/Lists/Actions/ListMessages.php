<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\ListProjection;
use App\Domain\Lists\Projections\Projections;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

/**
 * messages.list: the item's conversation as the viewer may see it (owners: `everyone` only).
 * Returns the newest page, oldest first; `before` (an earlier page's `next_cursor`) pages back,
 * and `limit` takes up to 100 messages a page.
 */
final class ListMessages
{
    /**
     * @param  array<string, mixed>  $input  before?, limit?
     * @return array{messages: array<int, array<string, mixed>>, next_cursor: string|null}
     */
    public function handle(User $actor, Item $item, array $input = []): array
    {
        $viewer = ListViewer::forItem($actor, $item)->mustSee();
        $data = Validator::make($input, [
            'before' => 'sometimes|nullable|string|max:26',
            'limit' => 'sometimes|nullable|integer|min:1|max:'.ListProjection::MESSAGE_PAGE,
        ])->validate();

        $before = isset($data['before']) ? (string) $data['before'] : null;
        $limit = isset($data['limit']) ? (int) $data['limit'] : ListProjection::MESSAGE_PAGE;

        return Projections::for($viewer)->messages($item, $before, $limit);
    }
}
