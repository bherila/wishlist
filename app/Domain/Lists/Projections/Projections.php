<?php

namespace App\Domain\Lists\Projections;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\ViewerRole;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Picks the projection for a viewer. A `none` viewer is a 404. */
final class Projections
{
    public static function for(ListViewer $viewer): ListProjection
    {
        return match ($viewer->role) {
            ViewerRole::Owner => new OwnerProjection($viewer),
            ViewerRole::Guest => new GuestProjection($viewer),
            ViewerRole::None => throw (new ModelNotFoundException)->setModel(WishList::class, [$viewer->list->id]),
        };
    }

    /**
     * The dashboard: lists the user owns, and lists shared with them, as cards.
     *
     * @return array{mine: array<int, array<string, mixed>>, shared: array<int, array<string, mixed>>}
     */
    public static function dashboard(User $user, bool $includeArchived = false): array
    {
        $lists = WishList::query()
            ->visibleTo($user)
            ->when(! $includeArchived, fn ($q) => $q->whereNull('archived_at'))
            ->orderByRaw('event_date is null')
            ->orderBy('event_date')
            ->orderBy('title')
            ->limit(500)
            ->get();

        // A fixed number of queries however many cards: roles, counts, owners and the guest
        // cards' unit counts are each loaded for every list at once.
        $viewers = ListViewer::forMany($user, $lists);
        OwnerProjection::preloadCards($lists);
        GuestProjection::preloadUnitCounts($lists->filter(fn (WishList $list): bool => $viewers[$list->id]->isGuest())->values(), $user);

        $mine = [];
        $shared = [];
        foreach ($lists as $list) {
            $viewer = $viewers[$list->id];
            $card = self::for($viewer)->card();
            if ($viewer->isOwner()) {
                $mine[] = $card;
            } else {
                $shared[] = $card;
            }
        }

        return ['mine' => $mine, 'shared' => $shared];
    }
}
