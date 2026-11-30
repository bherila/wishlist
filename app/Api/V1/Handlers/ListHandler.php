<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Domain\Lists\Actions\ArchiveList;
use App\Domain\Lists\Actions\CreateList;
use App\Domain\Lists\Actions\ListLists;
use App\Domain\Lists\Actions\ShowList;
use App\Domain\Lists\Actions\UpdateList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** lists.list, lists.get, lists.create, lists.update, lists.archive. */
final class ListHandler extends Handler
{
    public function index(Request $request, ListLists $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request)));
    }

    public function show(Request $request, ShowList $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->list($request)));
    }

    public function store(Request $request, CreateList $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->input($request)), 201);
    }

    public function update(Request $request, UpdateList $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->list($request), $this->input($request)));
    }

    public function archive(Request $request, ArchiveList $action): JsonResponse
    {
        return $this->data($action->handle($this->actor($request), $this->list($request)));
    }
}
