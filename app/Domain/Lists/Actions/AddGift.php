<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\DuplicateCheck\OwnedCheck;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\GuestProjection;
use App\Domain\Lists\Validation\GiftRules;
use App\Domain\Lists\Validation\ListOpen;
use App\Models\Gift;
use App\Models\ListEvent;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Support\Facades\DB;

/**
 * gifts.create: guests only. Records something the guest got the owner that is not on the
 * list, so the other guests do not buy it too. The owners never see it. Never touches the
 * list's updated_at. Returns the gift projection.
 */
final class AddGift
{
    /**
     * @param  array<string, mixed>  $input  name, notes?
     * @return array<string, mixed>
     */
    public function handle(User $actor, WishList $list, array $input): array
    {
        $viewer = ListViewer::for($actor, $list)->mustBeGuest();
        ListOpen::ensure($list);
        $data = GiftRules::validate($input, false);

        $gift = DB::transaction(function () use ($actor, $list, $data): Gift {
            $gift = Gift::query()->create(['list_id' => $list->id, 'user_id' => $actor->id, 'name' => $data['name'] ?? '', 'notes' => $data['notes'] ?? null]);
            ListEvent::record(ListEventType::GiftAdded, $list->id, $actor, data: ['gift_id' => $gift->id]);

            return $gift;
        });

        OwnedCheck::queue($gift);

        return GuestProjection::giftFor($viewer, $gift);
    }
}
