<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Models\Gift;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** gifts.delete: the guest who recorded the gift removes it. */
final class RemoveGift
{
    /** @return array{id: string, removed: true} */
    public function handle(User $actor, Gift $gift): array
    {
        ListViewer::for($actor, $gift->list)->mustBeGuest();

        DB::transaction(function () use ($actor, $gift): void {
            $gift = Gift::query()->lockForUpdate()->findOrFail($gift->id);
            if ($gift->user_id !== $actor->id && ($gift->recorded_by !== $actor->id || $gift->confirmed_at !== null)) {
                throw new AuthorizationException('Only the giver or the recorder before confirmation may remove this gift.');
            }
            $gift->delete();
            ListEvent::record(ListEventType::GiftRemoved, $gift->list_id, $actor, data: ['gift_id' => $gift->id, 'name' => $gift->name]);
        });

        return ['id' => $gift->id, 'removed' => true];
    }
}
