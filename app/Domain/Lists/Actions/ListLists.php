<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\Projections\Projections;
use App\Models\User;

/** lists.list: the dashboard, "Your lists" (owner cards) and "Shared with you" (guest cards). */
final class ListLists
{
    /** @return array{mine: array<int, array<string, mixed>>, shared: array<int, array<string, mixed>>} */
    public function handle(User $actor, bool $includeArchived = false): array
    {
        return Projections::dashboard($actor, $includeArchived);
    }
}
