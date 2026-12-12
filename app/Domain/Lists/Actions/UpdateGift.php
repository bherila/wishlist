<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\DuplicateCheck\OwnedCheck;
use App\Domain\Lists\GiftAccess;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\Projections\GuestProjection;
use App\Domain\Lists\Validation\GiftRules;
use App\Models\Gift;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** gifts.update: the guest who recorded the gift edits its name or notes. */
final class UpdateGift
{
    /**
     * @param  array<string, mixed>  $input  name?, notes?
     * @return array<string, mixed>
     */
    public function handle(User $actor, Gift $gift, array $input): array
    {
        $viewer = GiftAccess::mustGive($actor, $gift);
        $data = GiftRules::validate($input, true);

        $gift = DB::transaction(function () use ($gift, $data, $actor, $input): Gift {
            $gift = Gift::query()->lockForUpdate()->findOrFail($gift->id);
            if (isset($data['dismiss_warning'])) {
                $gift->owned_dismissed = $data['dismiss_warning'];
                unset($data['dismiss_warning']);
            }
            $gift->fill($data);
            $edited = $gift->isDirty(['name', 'notes']);
            $confirm = $gift->recorded_by !== null && $gift->confirmed_at === null
                && ($edited || ($input['confirm'] ?? false) === true);
            if ($confirm) {
                $gift->confirmed_at = now();
            }
            if ($gift->isDirty()) {
                $gift->save();
                ListEvent::record(ListEventType::GiftEdited, $gift->list_id, $actor, data: ['gift_id' => $gift->id]);
            }
            if ($edited || $confirm) {
                OwnedCheck::queue($gift);
            }

            return $gift;
        });

        return GuestProjection::giftFor($viewer, $gift);
    }
}
