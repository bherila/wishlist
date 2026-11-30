<?php

namespace App\Domain\Lists\Push;

use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Push\NotificationType;
use App\Push\PushMessage;
use App\Push\PushPayload;

/**
 * "{list} is a week away", for one viewer. It reads the list through that viewer's projection,
 * so only a guest's copy can say "3 of 9 still available"; anyone else's has list fields only.
 */
final readonly class EventReminderPush implements PushPayload
{
    public function __construct(private ListViewer $viewer) {}

    public function toPushMessage(): PushMessage
    {
        $list = $this->viewer->list;
        $card = Projections::for($this->viewer)->card();
        $date = $list->event_date?->format('l, F j') ?? 'next week';
        $available = isset($card['available_count'], $card['total_quantity']) && $card['total_quantity'] > 0
            ? ' '.$card['available_count'].' of '.$card['total_quantity'].' still available.'
            : '';

        return new PushMessage(
            NotificationType::Reminders,
            $list->title.' is a week away',
            'It\'s on '.$date.'.'.$available,
            '/lists/'.$list->id,
            'reminder-'.$list->id,
        );
    }
}
