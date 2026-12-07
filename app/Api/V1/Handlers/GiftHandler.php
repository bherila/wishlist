<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\AddGift;
use App\Domain\Lists\Actions\RemoveGift;
use App\Domain\Lists\Actions\UpdateGift;
use App\Models\Gift;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** gifts.create, gifts.update, gifts.delete (guests only; ListViewer refuses an owner with 403). */
final class GiftHandler extends Handler
{
    public function store(Request $request, AddGift $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->list($request), $this->input($request)), 201);
    }

    public function update(Request $request, UpdateGift $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->gift($request), $this->input($request)));
    }

    public function destroy(Request $request, RemoveGift $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->gift($request)));
    }

    private function gift(Request $request): Gift
    {
        return Gift::query()->findOrFail((string) $request->route('gift'));
    }
}
