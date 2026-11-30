<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * messages.list, messages.post.
 *
 * TODO(domain): wire to the domain Actions and ListViewer projections once they land.
 */
final class MessageHandler extends Handler
{
    public function index(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }
}
