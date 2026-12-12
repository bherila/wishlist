<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\GiftMatches;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MatchSource;
use App\Domain\Lists\Projections\GuestProjection;
use App\Models\Gift;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * gifts.matches.create: any guest of the list (or their agent) proposes that an item on the
 * list may be another guest's other gift. The giver then links or dismisses it. Guests only.
 */
final class ProposeGiftMatch
{
    /**
     * @param  array<string, mixed>  $input  item, reason?
     * @return array<string, mixed> the match projection
     */
    public function handle(User $actor, Gift $gift, array $input): array
    {
        ListViewer::for($actor, $gift->list)->mustBeGuest();
        $data = Validator::make($input, [
            'item' => ['required', 'string', 'max:26'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ])->validate();
        $item = Item::query()->whereNull('amount_paid_cents')->where('list_id', $gift->list_id)->findOrFail((string) $data['item']);

        $match = DB::transaction(fn () => GiftMatches::propose($gift, $item, MatchSource::Guest, isset($data['reason']) ? (string) $data['reason'] : null, $actor));

        return GuestProjection::matchFor($match);
    }
}
