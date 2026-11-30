<?php

namespace App\Domain\Lists\Events;

use App\Models\Item;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A guest put an item back. Guest-side only: never notify an owner of it. */
final class ItemReleased implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly Item $item,
        public readonly User $claimer,
        public readonly int $quantity,
    ) {}
}
