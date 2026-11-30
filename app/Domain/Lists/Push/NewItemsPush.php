<?php

namespace App\Domain\Lists\Push;

use App\Models\Item;
use App\Models\WishList;
use App\Push\NotificationType;
use App\Push\PushMessage;
use App\Push\PushPayload;

/** "New on {list}: …", to guests who turned on new-item notifications. List and item fields only. */
final readonly class NewItemsPush implements PushPayload
{
    /** @param  list<Item>  $items */
    public function __construct(private WishList $list, private array $items) {}

    public function toPushMessage(): PushMessage
    {
        $names = array_map(fn (Item $item): string => $item->name, $this->items);
        $count = count($names);

        return new PushMessage(
            NotificationType::NewItems,
            $count === 1 ? 'New on '.$this->list->title : $count.' new items on '.$this->list->title,
            implode(', ', array_slice($names, 0, 5)).($count > 5 ? ' and '.($count - 5).' more' : ''),
            '/lists/'.$this->list->id,
            'new-items-'.$this->list->id,
        );
    }
}
