<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\GiftAccess;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\Projections\GuestProjection;
use App\Models\GiftMatch;
use App\Models\ListEvent;
use App\Models\User;

/** gifts.matches.dismiss: the giver says the item is not their gift. It is not proposed again by the check. */
final class DismissGiftMatch
{
    /** @return array<string, mixed> the match projection */
    public function handle(User $actor, GiftMatch $match): array
    {
        GiftAccess::mustGive($actor, $match->gift);
        if ($match->dismissed_at === null) {
            $match->forceFill(['dismissed_at' => now()])->save();
            ListEvent::record(ListEventType::GiftMatchDismissed, $match->gift->list_id, $actor, $match->item_id, data: ['gift_id' => $match->gift_id]);
        }

        return GuestProjection::matchFor($match);
    }
}
