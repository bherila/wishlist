<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\Events\ItemClaimed;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\Claim;
use App\Models\Item;
use App\Models\ItemFollower;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * claims.claim: guests only (an owner gets 403, a stranger 404). Sets how many of the item the
 * guest is getting; claiming again changes the quantity. The item row is locked for the whole
 * check-and-write, so two guests racing for the last unit cannot both get it, and no claim can
 * raise the total past the item's quantity. When the owner lowers the quantity below what is
 * already claimed, the item stays over-claimed until guests lower or release their claims,
 * which is always allowed; availability shows 0, never a negative number.
 *
 * Never touches the item's or the list's updated_at: an owner could read a claim off it.
 * Returns the guest item projection.
 */
final class ClaimItem
{
    /** @return array<string, mixed> */
    public function handle(User $actor, Item $item, int $quantity = 1): array
    {
        $viewer = ListViewer::forItem($actor, $item)->mustBeGuest();
        ListOpen::ensure($item->list);
        Validator::make(['quantity' => $quantity], ['quantity' => 'required|integer|min:1|max:1000'])->validate();

        [$claim, $previous] = DB::transaction(function () use ($actor, $item, $quantity): array {
            /** @var Item $locked */
            $locked = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            $claim = Claim::query()->where('item_id', $locked->id)->where('user_id', $actor->id)->first();
            $previous = $claim === null ? 0 : $claim->quantity;
            $others = (int) Claim::query()
                ->where('item_id', $locked->id)
                ->where('user_id', '!=', $actor->id)
                ->sum('quantity');
            // Lowering (or keeping) one's own claim is always allowed, even when the owner has
            // since lowered the quantity below what is claimed; only an increase is held to
            // what is left.
            if ($quantity > $previous && $others + $quantity > $locked->quantity) {
                $left = max(0, $locked->quantity - $others);
                throw ValidationException::withMessages([
                    'quantity' => $left === 0 ? 'Someone else is already getting this.' : "Only {$left} still available.",
                ]);
            }

            if ($claim === null) {
                $claim = Claim::query()->create(['item_id' => $locked->id, 'user_id' => $actor->id, 'quantity' => $quantity]);
            } elseif ($claim->quantity !== $quantity) {
                Claim::query()->whereKey($claim->id)->update(['quantity' => $quantity]);
                $claim->quantity = $quantity;
                $claim->syncOriginal();
            }

            if ($previous !== $quantity) {
                ListEvent::record(
                    $previous === 0 ? ListEventType::Claimed : ListEventType::ClaimChanged,
                    $locked->list_id,
                    $actor,
                    $locked->id,
                    data: ['quantity' => $quantity, 'previous' => $previous],
                );
            }
            ItemFollower::follow($locked, $actor);

            return [$claim, $previous];
        });

        if ($previous !== $quantity) {
            ItemClaimed::dispatch($claim, $item, $actor, $previous);
        }

        $item->unsetRelation('claims');

        return Projections::for($viewer)->item($item);
    }
}
