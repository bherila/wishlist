<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * claims.claim, claims.release (guests only).
 *
 * TODO(domain): wire to the domain Actions and ListViewer projections once they land.
 */
final class ClaimHandler extends Handler
{
    public function claim(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function release(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }
}
