<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\CreateItem;
use App\Domain\Lists\Actions\DeleteItem;
use App\Domain\Lists\Actions\ReorderItems;
use App\Domain\Lists\Actions\SetItemMuted;
use App\Domain\Lists\Actions\SuggestItemDetails;
use App\Domain\Lists\Actions\UpdateItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** items.create, items.update, items.delete, items.move_to_already_have, items.reorder, items.follow, items.unfollow, items.suggest_details. */
final class ItemHandler extends Handler
{
    public function store(Request $request, CreateItem $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->list($request), $this->input($request)), 201);
    }

    public function update(Request $request, UpdateItem $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->item($request), $this->input($request)));
    }

    public function destroy(Request $request, DeleteItem $action): JsonResponse
    {
        $action->handle($this->actor($request), $this->item($request));

        return $this->data(null);
    }

    public function moveToAlreadyHave(Request $request, DeleteItem $action): JsonResponse
    {
        $action->handle($this->actor($request), $this->item($request), moveToAlreadyHave: true);

        return $this->data(null);
    }

    public function reorder(Request $request, ReorderItems $action): JsonResponse
    {
        $action->handle($this->actor($request), $this->list($request), $this->input($request));

        return $this->data(null);
    }

    public function follow(Request $request, SetItemMuted $action): JsonResponse
    {
        $action->handle($this->actor($request), $this->item($request), false);

        return $this->data(null);
    }

    public function unfollow(Request $request, SetItemMuted $action): JsonResponse
    {
        $action->handle($this->actor($request), $this->item($request), true);

        return $this->data(null);
    }

    public function suggestDetails(Request $request, SuggestItemDetails $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request)));
    }
}
