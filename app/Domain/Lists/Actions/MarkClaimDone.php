<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Models\Claim;
use App\Models\Item;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * claims.update: guests only. Marks the guest's own claim done (bought, wrapped or given), or
 * not done again, so the other guests can see it is taken care of. Marking what is already so
 * changes and records nothing. Like every claim write it never touches the item's or the list's
 * updated_at. Returns the guest item projection.
 */
final class MarkClaimDone
{
    /** @return array<string, mixed> */
    public function handle(User $actor, Item $item, ?bool $done, ?bool $reimbursed = null): array
    {
        $viewer = ListViewer::forItem($actor, $item)->mustBeGuest();

        DB::transaction(function () use ($actor, $item, $done, $reimbursed): void {
            $locked = Item::query()->lockForUpdate()->findOrFail($item->id);
            $claim = Claim::query()->where('item_id', $item->id)->where('user_id', $actor->id)->lockForUpdate()->first();
            if ($claim === null) {
                throw ValidationException::withMessages(['done' => 'Claim it first, then mark it done.']);
            }
            if ($claim->recorded_by !== null && $claim->confirmed_at === null) {
                $claim->confirmed_at = now();
                $claim->save();
            }
            if ($reimbursed !== null) {
                if ($locked->amount_paid_cents === null) {
                    throw ValidationException::withMessages(['reimbursed' => 'Only owner purchases can be reimbursed.']);
                }
                $claim->reimbursed = $reimbursed;
                $claim->save();
            }
            if ($done === null || ($claim->done_at !== null) === $done) {
                return;
            }
            $claim->done_at = $done ? now() : null;
            $claim->save();
            ListEvent::record($done ? ListEventType::ClaimDone : ListEventType::ClaimUndone, $item->list_id, $actor, $item->id);
        });

        $item->unsetRelation('claims');

        return Projections::for($viewer)->item($item);
    }
}
