<?php

namespace App\Listeners\Lists;

use App\Domain\Lists\AudiencePushPolicy;
use App\Domain\Lists\Events\MessagePosted;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Mail\ListThreads;
use App\Domain\Lists\Mail\ThreadMessages;
use App\Domain\Lists\MessageRecipients;
use App\Domain\Lists\Push\MessagePush;
use App\Domain\Lists\StillMayRead;
use App\Mail\Outbound;
use App\Mail\Recipients\RecipientPolicy;
use App\Mail\ThreadMessageMail;
use App\Models\ItemMessage;
use App\Push\SendsPush;
use App\Support\Mail\Audience;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A new message (a person's, or a system notice such as "… changed this item after you claimed
 * it") goes to the item's followers by email and push.
 *
 * Recipients are computed now, at send time, and three rules must agree before anyone gets it:
 * MessageRecipients (the domain: followers who are active members allowed to read the audience,
 * minus the author and muted followers), the mail RecipientPolicy (the same, plus the person's
 * email switch) and ListViewer::canRead() for each recipient. An owner never receives a
 * `guests` message: each rule refuses it on its own, and ThreadMessageMail and
 * AudiencePushPolicy refuse it again.
 *
 * ItemChangedAfterClaim has no listener of its own: its notice is a message, and reaches the
 * claimers through here, once.
 */
final class SendMessageNotifications implements ShouldQueue
{
    public function __construct(
        private readonly RecipientPolicy $policy,
        private readonly ThreadMessages $threads,
        private readonly SendsPush $push,
    ) {}

    public function handle(MessagePosted $event): void
    {
        $message = ItemMessage::query()->with(['item.list', 'author'])->find($event->message->id);
        if ($message === null) {
            return;
        }
        $item = $message->item;
        $list = $item->list;
        $audience = Audience::from($message->audience->value);

        $allowed = MessageRecipients::for($message)
            ->filter(fn ($user): bool => ListViewer::for($user, $list)->canRead($message->audience))
            ->keyBy('id');
        if ($allowed->isEmpty()) {
            return;
        }

        $data = $this->threads->data($message);
        foreach ($this->policy->recipientsFor(ListThreads::subject($item), $audience, $message->author_id) as $follower) {
            $user = $allowed->get($follower->userId);
            if ($user === null) {
                continue;
            }
            Outbound::send((new ThreadMessageMail(
                $follower->ownerSide ? $data->forOwnerSide() : $data,
                $this->threads->recipient($follower, $item, $audience),
            ))->through([StillMayRead::of($user, $list, $message->audience)]));
        }

        $this->push->toUsers($allowed->values(), (new MessagePush($message))->toPushMessage(), new AudiencePushPolicy($list, $message->audience));
    }
}
