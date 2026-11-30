<?php

namespace App\Domain\Lists\Events;

use App\Models\Item;
use App\Models\ItemMessage;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An owner edited or deleted an item someone had claimed. The domain has already posted
 * `$notice`, a `guests`-audience system message, and fired MessagePosted for it; a listener
 * that emails the thread should not send a second email for this event.
 */
final class ItemChangedAfterClaim implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const UPDATED = 'updated';

    public const DELETED = 'deleted';

    /**
     * @param  self::UPDATED|self::DELETED  $change
     * @param  list<int>  $claimerIds
     */
    public function __construct(
        public readonly Item $item,
        public readonly User $editor,
        public readonly string $change,
        public readonly array $claimerIds,
        public readonly ItemMessage $notice,
    ) {}
}
