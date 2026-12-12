<?php

namespace App\Domain\Lists;

use App\Domain\Lists\Events\ItemChangedAfterClaim;
use App\Domain\Lists\Events\MessagePosted;
use App\Models\Item;
use App\Models\ItemMessage;
use App\Models\User;

/**
 * When an owner edits or deletes a claimed item, the claimers hear about it in the `guests`
 * lane as a system message. The owner sees nothing different. Lowering the quantity below the
 * claimed total is an edit like any other, and the notice also gives the new numbers.
 */
final class ClaimerNotice
{
    /**
     * Post the notice inside the caller's transaction; null when nobody had claimed the item.
     *
     * @param  ItemChangedAfterClaim::UPDATED|ItemChangedAfterClaim::DELETED  $change
     */
    public static function post(Item $item, User $editor, string $change): ?ItemChangedAfterClaim
    {
        /** @var list<int> $claimerIds */
        $claimerIds = $item->claims()->orderBy('id')->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
        if ($claimerIds === []) {
            return null;
        }

        $body = $change === ItemChangedAfterClaim::DELETED
            ? sprintf('%s removed this item after you claimed it.', $editor->name)
            : sprintf('%s changed this item after you claimed it.', $editor->name);
        if ($change === ItemChangedAfterClaim::UPDATED) {
            if ($item->amount_paid_cents !== null) {
                $body .= ' The owner already bought this. Do not buy another. You can reimburse the owner and give it, or release your claim.';
            } elseif ($item->wasChanged('amount_paid_cents')) {
                $body .= ' The owner no longer lists this as already purchased. Check the item before buying.';
            }
            // The owner lowered the quantity below what is claimed: say so, so the claimers
            // can sort out who puts theirs back. The owner never sees this lane.
            $claimed = (int) $item->claims()->sum('quantity');
            if ($claimed > $item->quantity) {
                $body .= sprintf(' It now asks for %d, and %d are claimed.', $item->quantity, $claimed);
            }
        }

        $notice = new ItemMessage([
            'item_id' => $item->id,
            'author_id' => null,
            'audience' => MessageAudience::Guests,
            'body' => $body,
            'source' => MessageSource::System,
        ]);
        $notice->save();

        return new ItemChangedAfterClaim($item, $editor, $change, $claimerIds, $notice);
    }

    /** Fire the events after the transaction has committed. */
    public static function dispatch(ItemChangedAfterClaim $event): void
    {
        MessagePosted::dispatch($event->notice);
        event($event);
    }
}
