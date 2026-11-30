<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * lists.list, lists.get, lists.create, lists.update, lists.archive.
 *
 * TODO(domain): wire to the domain Actions and ListViewer projections once they land.
 */
final class ListHandler extends Handler
{
    public function index(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function show(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function update(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function archive(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }
}
