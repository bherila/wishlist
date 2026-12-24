<?php

namespace App\Http\Controllers;

use App\Domain\Lists\Invitations\ListLinks;
use App\Domain\Lists\ListViewer;
use App\Http\Requests\ListLinkRequest;
use App\Models\ListLink;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** The links owners share themselves. Session only, never an API operation: no agent token can read an address. */
final class ListLinkController extends Controller
{
    public function __construct(private readonly ListLinks $links) {}

    public function index(string $list, #[CurrentUser] User $user): JsonResponse
    {
        $wishList = WishList::query()->findOrFail($list);
        ListViewer::for($user, $wishList)->mustOwn();
        $this->links->refresh($wishList);

        return response()->json(['links' => $this->links->waiting($wishList)->map(fn (ListLink $link): array => self::present($link, $user))])
            ->header('Cache-Control', 'no-store');
    }

    public function store(ListLinkRequest $request, string $list, #[CurrentUser] User $user): JsonResponse
    {
        $link = $this->links->make($user, WishList::query()->findOrFail($list), $request->validated('label'));

        return response()->json(['link' => self::present($link, $user)], 201)->header('Cache-Control', 'no-store');
    }

    public function destroy(string $list, string $link, #[CurrentUser] User $user): Response
    {
        $this->links->cancel($user, ListLink::query()->where('list_id', $list)->findOrFail((int) $link));

        return response()->noContent();
    }

    /** @return array{id: int, url: string|null, label: string|null, used: bool, expires_at: string} */
    private static function present(ListLink $link, User $viewer): array
    {
        return [
            'id' => $link->id,
            // Whoever has the address can join, so only the owner who made it sees it.
            'url' => $link->code === null || $link->created_by_id !== $viewer->id ? null : route('join', ['code' => $link->code]),
            'label' => $link->label,
            'used' => $link->inviteLinkStatus() === 'used',
            'expires_at' => $link->expires_at->toIso8601String(),
        ];
    }
}
