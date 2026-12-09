<?php

namespace App\Domain\Lists;

use App\Models\Gift;
use App\Models\GiftMatch;
use App\Models\Item;
use App\Models\ListEvent;
use App\Models\User;

/** Recording a proposed match, shared by a guest's proposal and the server's duplicate check. */
final class GiftMatches
{
    /**
     * Proposes that $item may be $gift. A pair already proposed is returned as it is; one the
     * giver dismissed stays dismissed unless a guest proposes it again by hand.
     */
    public static function propose(Gift $gift, Item $item, MatchSource $source, ?string $reason, ?User $proposer): GiftMatch
    {
        $existing = GiftMatch::query()->where('gift_id', $gift->id)->where('item_id', $item->id)->first();
        if ($existing !== null) {
            if ($existing->dismissed_at !== null && $source === MatchSource::Guest) {
                $existing->forceFill(['dismissed_at' => null, 'source' => $source, 'reason' => $reason, 'proposed_by_id' => $proposer?->id])->save();
                ListEvent::record(ListEventType::GiftMatchProposed, $gift->list_id, $proposer, $item->id, data: ['gift_id' => $gift->id, 'source' => $source->value]);
            }

            return $existing;
        }

        $match = GiftMatch::query()->create([
            'gift_id' => $gift->id,
            'item_id' => $item->id,
            'source' => $source,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 500),
            'proposed_by_id' => $proposer?->id,
        ]);
        ListEvent::record(ListEventType::GiftMatchProposed, $gift->list_id, $proposer, $item->id, data: ['gift_id' => $gift->id, 'source' => $source->value]);

        return $match;
    }
}
