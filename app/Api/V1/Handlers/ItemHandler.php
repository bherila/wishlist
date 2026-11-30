<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * items.create, items.update, items.delete, items.reorder, items.follow, items.unfollow.
 *
 * TODO(domain): wire to the domain Actions and ListViewer projections once they land.
 */
final class ItemHandler extends Handler
{
    public function store(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function update(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function destroy(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function reorder(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function follow(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function unfollow(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }
}
