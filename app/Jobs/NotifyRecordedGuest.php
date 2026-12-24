<?php

namespace App\Jobs;

use App\Domain\Lists\AudiencePushPolicy;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\StillMayRead;
use App\Mail\GuestRecordingMail;
use App\Mail\Outbound;
use App\Models\Claim;
use App\Models\Gift;
use App\Models\NotificationPreference;
use App\Push\NotificationType;
use App\Push\PushMessage;
use App\Push\SendsPush;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Resolve the record and membership again at delivery. Never send the note or gift details. */
final class NotifyRecordedGuest implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly ?int $claimId, public readonly ?string $giftId) {}

    public function handle(SendsPush $push): void
    {
        $record = $this->claimId !== null ? Claim::query()->find($this->claimId) : Gift::query()->find($this->giftId);
        if (! $record || $record->recorded_by === null || $record->confirmed_at !== null) {
            return;
        }
        if ($record instanceof Claim && $record->item->trashed()) {
            return;
        }
        $list = $record instanceof Claim ? $record->item->list : $record->list;
        $giver = $record->user;
        if (! $giver->canLogin() || ! ListViewer::for($giver, $list)->isGuest()) {
            return;
        }

        $path = '/lists/'.$list->id.'#'.($record instanceof Claim ? 'claim-'.$record->item_id : 'gift-'.$record->id);
        if (NotificationPreference::forUser($giver)->wants(NotificationType::Messages, 'email')) {
            Outbound::send((new GuestRecordingMail($giver->email, $path))->through([StillMayRead::of($giver, $list, MessageAudience::Guests)]));
        }
        $push->toUsers([$giver], new PushMessage(NotificationType::Messages, 'Review a gift',
            'Another guest recorded a gift for you. Confirm, correct or remove it.', $path),
            new AudiencePushPolicy($list, MessageAudience::Guests));
    }
}
