<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\AddGift;
use App\Domain\Lists\Actions\DismissGiftMatch;
use App\Domain\Lists\Actions\LinkGift;
use App\Domain\Lists\Actions\ProposeGiftMatch;
use App\Domain\Lists\Actions\RemoveGift;
use App\Domain\Lists\Actions\UpdateGift;
use App\Models\Gift;
use App\Models\GiftMatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** gifts.* and gifts.matches.* (guests only; ListViewer refuses an owner with 403). */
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

    public function propose(Request $request, ProposeGiftMatch $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->gift($request), $this->input($request)), 201);
    }

    public function dismiss(Request $request, DismissGiftMatch $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), GiftMatch::query()->findOrFail((string) $request->route('match'))));
    }

    public function link(Request $request, LinkGift $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->gift($request), $this->input($request)));
    }

    private function gift(Request $request): Gift
    {
        return Gift::query()->findOrFail((string) $request->route('gift'));
    }
}
