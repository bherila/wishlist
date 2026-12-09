<?php

namespace App\Domain\Lists;

use App\Models\Gift;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** Who may change a gift: a guest of its list (else 404/403, as ListViewer decides) who recorded it. */
final class GiftAccess
{
    public static function mustGive(User $actor, Gift $gift): ListViewer
    {
        $viewer = ListViewer::for($actor, $gift->list)->mustBeGuest();
        if ($gift->user_id !== $actor->id) {
            throw new AuthorizationException('Only the person who recorded this gift can change it.');
        }

        return $viewer;
    }
}
