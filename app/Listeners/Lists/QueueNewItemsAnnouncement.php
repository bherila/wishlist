<?php

namespace App\Listeners\Lists;

use App\Domain\Lists\Events\ItemAdded;
use App\Jobs\AnnounceNewItems;

/**
 * "New items on shared lists" is a digest, not one message per item: an owner filling a
 * registry adds dozens in one sitting. Each new item schedules the list's announcement
 * AnnounceNewItems::DELAY_MINUTES out; while one is waiting, more items join it.
 */
final class QueueNewItemsAnnouncement
{
    public function handle(ItemAdded $event): void
    {
        AnnounceNewItems::dispatch($event->item->list_id)->delay(now()->addMinutes(AnnounceNewItems::DELAY_MINUTES));
    }
}
