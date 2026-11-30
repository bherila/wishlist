<?php

namespace App\Domain\Lists\Events;

use App\Models\Claim;
use App\Models\Item;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A guest claimed an item, or changed how many they are getting. Guest-side only: a listener
 * must never notify an owner of it.
 */
final class ItemClaimed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly Claim $claim,
        public readonly Item $item,
        public readonly User $claimer,
        public readonly int $previousQuantity,
    ) {}
}
