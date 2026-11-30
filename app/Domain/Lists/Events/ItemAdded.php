<?php

namespace App\Domain\Lists\Events;

use App\Models\Item;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** An owner added an item (the "new items on shared lists" notification). */
final class ItemAdded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Item $item, public readonly User $owner) {}
}
