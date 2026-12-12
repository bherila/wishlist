<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\GiftAccess;
use App\Domain\Lists\ListEventType;
use App\Models\Claim;
use App\Models\Gift;
use App\Models\Item;
use App\Models\ListEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * gifts.link: the giver says an item on the list is the other gift they already got. The gift
 * becomes their claim on the item, marked done, so the other guests see it is taken; the gift
 * and its matches are removed. A claim they already hold on the item keeps its quantity. Like
 * claiming, it is refused when nobody else's claims leave room, and it never touches the item.
 * Returns the guest item projection.
 */
final class LinkGift
{
    public function __construct(private readonly ClaimItem $claim, private readonly MarkClaimDone $done) {}

    /**
     * @param  array<string, mixed>  $input  item
     * @return array<string, mixed>
     */
    public function handle(User $actor, Gift $gift, array $input): array
    {
        GiftAccess::mustGive($actor, $gift);
        $data = Validator::make($input, ['item' => ['required', 'string', 'max:26']])->validate();
        $item = Item::query()->where('list_id', $gift->list_id)->findOrFail((string) $data['item']);

        return DB::transaction(function () use ($actor, $gift, $item): array {
            // Two links of one gift at once (two tabs, a double click) must not both become
            // claims: hold the gift's row, and refuse when another link already took it.
            $gift = Gift::query()->whereKey($gift->id)->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(Gift::class, [$gift->id]);
            $item = Item::query()->whereNull('amount_paid_cents')->lockForUpdate()->findOrFail($item->id);
            $held = (int) Claim::query()->where('item_id', $item->id)->where('user_id', $actor->id)->value('quantity');
            $this->claim->handle($actor, $item, max(1, $held));
            if ($held === 0 && $gift->recorded_by !== null) {
                Claim::query()->where('item_id', $item->id)->where('user_id', $actor->id)->update([
                    'recorded_by' => $gift->recorded_by, 'recording_note' => $gift->recording_note,
                    'created_at' => $gift->created_at, 'confirmed_at' => now(),
                ]);
            }
            $projection = $this->done->handle($actor, $item, true);
            if (Gift::query()->whereKey($gift->id)->delete() !== 1) {
                throw (new ModelNotFoundException)->setModel(Gift::class, [$gift->id]);
            }
            ListEvent::record(ListEventType::GiftLinked, $item->list_id, $actor, $item->id, data: ['gift_id' => $gift->id, 'name' => $gift->name]);

            return $projection;
        });
    }
}
