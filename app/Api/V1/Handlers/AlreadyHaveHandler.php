<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\AddAlreadyHave;
use App\Domain\Lists\Actions\RemoveAlreadyHave;
use App\Domain\Lists\Actions\UpdateAlreadyHave;
use App\Models\AlreadyHave;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** already_have.* (owners only; ListViewer refuses a guest with 403). */
final class AlreadyHaveHandler extends Handler
{
    public function store(Request $request, AddAlreadyHave $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->list($request), $this->input($request)), 201);
    }

    public function update(Request $request, UpdateAlreadyHave $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->entry($request), $this->input($request)));
    }

    public function destroy(Request $request, RemoveAlreadyHave $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->entry($request)));
    }

    private function entry(Request $request): AlreadyHave
    {
        return AlreadyHave::query()->findOrFail((string) $request->route('entry'));
    }
}
