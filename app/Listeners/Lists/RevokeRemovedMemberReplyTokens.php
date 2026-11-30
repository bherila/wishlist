<?php

namespace App\Listeners\Lists;

use App\Domain\Lists\Events\MemberRemoved;
use App\Domain\Lists\Mail\ListThreads;
use App\Models\Item;
use App\Support\InboundMail\ReplyAddress;

/**
 * A removed member's reply addresses for that list stop working at once (synchronously, so there
 * is no window in which an old email can still post). Their addresses for other lists keep
 * working. A held reply of theirs can no longer be released either: releaseHeld() re-checks the
 * token.
 */
final class RevokeRemovedMemberReplyTokens
{
    public function __construct(private readonly ReplyAddress $replyAddress) {}

    public function handle(MemberRemoved $event): void
    {
        $userId = $event->member->user_id;
        if ($userId === null) {
            return;
        }

        Item::withTrashed()
            ->where('list_id', $event->member->list_id)
            ->pluck('id')
            ->each(fn (string $itemId) => $this->replyAddress->revokeForRecipient($userId, ListThreads::subject($itemId)));
    }
}
