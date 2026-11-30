<?php

namespace App\Domain\Lists\Mail;

use App\Domain\Lists\ListViewer;
use App\Models\User;
use App\Support\InboundMail\Contracts\ReplyParticipants;
use App\Support\InboundMail\ReplySubject;

/**
 * The inbound pipeline's view of people, from the domain: the bound address is the account's
 * provider-verified email (none for a disabled account, so its replies are dropped), and
 * owner-side means ListViewer says owner for the item's list.
 */
final class ListReplyParticipants implements ReplyParticipants
{
    public function emailFor(int $userId): ?string
    {
        $user = User::query()->find($userId);
        if ($user === null || ! $user->canLogin()) {
            return null;
        }

        return $user->email !== '' ? $user->email : null;
    }

    public function isOwnerSide(ReplySubject $subject, int $userId): bool
    {
        $item = ListThreads::item($subject);
        $user = User::query()->find($userId);
        if ($item === null || $user === null) {
            return false;
        }

        return ListViewer::for($user, $item->list)->isOwner();
    }
}
