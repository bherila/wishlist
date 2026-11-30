<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * members.list, members.invite, members.resend, members.remove, invites.suggest.
 *
 * TODO(domain): wire to the domain Actions and ListViewer projections once they land.
 */
final class MemberHandler extends Handler
{
    public function index(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function resend(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function destroy(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }

    public function suggest(Request $request): JsonResponse
    {
        return $this->notImplemented($request);
    }
}
