<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\Events\ItemReleased;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Models\Claim;
use App\Models\Item;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * claims.release ("Put it back"): guests only. Deletes the guest's claim; releasing nothing is
 * a no-op. Never touches the item's or the list's updated_at. Returns the guest item projection.
 */
final class ReleaseClaim
{
    /** @return array<string, mixed> */
    public function handle(User $actor, Item $item, ?int $withdraw = null): array
    {
        $viewer = ListViewer::forItem($actor, $item)->mustBeGuest();

        $giver = $actor;
        $released = DB::transaction(function () use ($actor, $item, $withdraw, &$giver): int {
            Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $claims = Claim::query()->where('item_id', $item->id)->lockForUpdate();
            $claim = $withdraw === null ? $claims->where('user_id', $actor->id)->first() : $claims->find($withdraw);
            if ($claim === null) {
                return 0;
            }
            if ($withdraw !== null) {
                if ($claim->recorded_by !== $actor->id || $claim->confirmed_at !== null) {
                    throw new AuthorizationException('Only your unconfirmed recordings can be withdrawn.');
                }
                $giver = $claim->user;
            }
            Claim::query()->whereKey($claim->id)->delete();
            ListEvent::record(ListEventType::Released, $item->list_id, $actor, $item->id, data: ['quantity' => $claim->quantity]);

            return $claim->quantity;
        });

        if ($released > 0) {
            ItemReleased::dispatch($item, $giver, $released);
        }

        $item->unsetRelation('claims');

        return Projections::for($viewer)->item($item);
    }
}
