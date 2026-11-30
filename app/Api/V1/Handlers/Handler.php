<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The thin layer between an /api/v1 route and the domain. A handler validates its input,
 * calls one domain Action or ListViewer projection and shapes the result as its
 * operation's output schema declares. It holds no business rule and never decides who
 * may see what: ListViewer does.
 */
abstract class Handler
{
    /**
     * Until the domain Actions and projections land, an operation answers 501 rather
     * than inventing its own rules.
     */
    protected function notImplemented(Request $request): JsonResponse
    {
        $route = $request->route();
        $name = $route === null ? null : $route->getName();

        return new JsonResponse([
            'message' => 'This operation is declared but not implemented yet.',
            'operation' => is_string($name) ? substr($name, strlen('api.v1.')) : null,
        ], 501);
    }
}
