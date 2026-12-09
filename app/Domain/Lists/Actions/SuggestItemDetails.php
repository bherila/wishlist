<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\MemberRole;
use App\Models\Item;
use App\Models\ListMember;
use App\Models\User;

/**
 * items.suggest_details: the details (Size, Colour, ...) the actor has already used on items of
 * lists they own, so the editor can offer "M" or "10.5 wide" again. Owner-side data only: it
 * reads item specs of owned lists, never claims, and never a list the actor is only a guest on.
 */
final class SuggestItemDetails
{
    /** Most recent items read. */
    public const SCAN = 500;

    public const NAMES = 30;

    public const VALUES_PER_NAME = 6;

    /** @return list<array{name: string, values: list<string>}> */
    public function handle(User $actor): array
    {
        $owned = ListMember::query()
            ->where('user_id', $actor->id)
            ->where('role', MemberRole::Owner->value)
            ->whereNull('removed_at')
            ->select('list_id');

        $items = Item::query()
            ->whereIn('list_id', $owned)
            ->whereNotNull('specs')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::SCAN)
            ->get(['id', 'specs']);

        // Newest first: the first spelling of a name or value seen is the one kept.
        /** @var array<string, array{name: string, values: array<string, string>}> $byName */
        $byName = [];
        foreach ($items as $item) {
            foreach ($item->specs ?? [] as $spec) {
                $key = mb_strtolower($spec['name']);
                if (! isset($byName[$key])) {
                    if (count($byName) >= self::NAMES) {
                        continue;
                    }
                    $byName[$key] = ['name' => $spec['name'], 'values' => []];
                }
                $valueKey = mb_strtolower($spec['value']);
                if (count($byName[$key]['values']) < self::VALUES_PER_NAME && ! isset($byName[$key]['values'][$valueKey])) {
                    $byName[$key]['values'][$valueKey] = $spec['value'];
                }
            }
        }

        return array_values(array_map(
            fn (array $entry): array => ['name' => $entry['name'], 'values' => array_values($entry['values'])],
            $byName,
        ));
    }
}
