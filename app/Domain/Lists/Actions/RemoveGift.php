<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\GiftAccess;
use App\Domain\Lists\ListEventType;
use App\Models\Gift;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** gifts.delete: the guest who recorded the gift removes it. */
final class RemoveGift
{
    /** @return array{id: string, removed: true} */
    public function handle(User $actor, Gift $gift): array
    {
        GiftAccess::mustGive($actor, $gift);

        DB::transaction(function () use ($actor, $gift): void {
            $gift->delete();
            ListEvent::record(ListEventType::GiftRemoved, $gift->list_id, $actor, data: ['gift_id' => $gift->id, 'name' => $gift->name]);
        });

        return ['id' => $gift->id, 'removed' => true];
    }
}
