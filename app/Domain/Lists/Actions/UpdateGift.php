<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\GiftAccess;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\Projections\GuestProjection;
use App\Domain\Lists\Validation\GiftRules;
use App\Models\Gift;
use App\Models\ListEvent;
use App\Models\User;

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

        $gift->fill($data);
        if ($gift->isDirty()) {
            $gift->save();
            ListEvent::record(ListEventType::GiftEdited, $gift->list_id, $actor, data: ['gift_id' => $gift->id]);
        }

        return GuestProjection::giftFor($viewer, $gift);
    }
}
