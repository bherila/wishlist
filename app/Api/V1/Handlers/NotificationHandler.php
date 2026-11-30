<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * notifications.preferences.get/update, push.subscriptions.create/delete.
 *
 * TODO(domain): wire to the domain Actions and ListViewer projections once they land.
 */
final class NotificationHandler extends Handler
{
    public function show(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function update(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function subscribe(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }
}
