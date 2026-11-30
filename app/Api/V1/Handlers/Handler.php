<?php

declare(strict_types=1);

namespace App\Api\V1\Handlers;

use App\Models\Item;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;

/**
 * The thin layer between an /api/v1 route and the domain. A handler resolves the route's
 * records, calls one domain Action (App\Domain\Lists\Actions) and answers `{data: ...}`.
 * It holds no business rule and never decides who may see what: ListViewer does, inside
 * the Action, and answers 404 to a non-member and 403 to a member who may not act.
 */
abstract class Handler
{
    protected function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new LogicException('An /api/v1 handler ran without a caller.');
    }

    protected function list(Request $request): WishList
    {
        return WishList::query()->findOrFail((string) $request->route('list'));
    }

    protected function item(Request $request): Item
    {
        return Item::query()->findOrFail((string) $request->route('item'));
    }

    protected function member(Request $request, WishList $list): ListMember
    {
        return ListMember::query()->where('list_id', $list->id)->findOrFail((string) $request->route('member'));
    }

    /** @return array<string, mixed> the request's input, without its path parameters */
    protected function input(Request $request): array
    {
        $route = $request->route();
        $parameters = $route === null ? [] : array_keys($route->parameters());

        return array_diff_key($request->all(), array_flip($parameters));
    }

    protected function data(mixed $data, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status);
    }
}
