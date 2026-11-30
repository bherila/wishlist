<?php

namespace App\Domain\Lists\Projections;

use App\Models\Item;
use App\Models\ItemMessage;
use App\Models\ListMember;
use App\Models\WishList;

/**
 * What one viewer may see of a list. The array shapes are the API contract (docs/DOMAIN.md).
 * OwnerProjection is blind: no claims, no availability, no guests-audience messages, and
 * nothing that changes when those do. GuestProjection is a superset of it.
 */
interface ListProjection
{
    /** @return array<string, mixed> */
    public function list(): array;

    /** @return array<string, mixed> */
    public function card(): array;

    /** @return array<string, mixed> */
    public function item(Item $item): array;

    /** @return array<int, array<string, mixed>> */
    public function messages(Item $item): array;

    /** @return array<string, mixed> */
    public function message(ItemMessage $message): array;

    /** @return array<int, array<string, mixed>> */
    public function members(): array;

    /** @return array<string, mixed> */
    public function member(ListMember $member): array;

    public function wishList(): WishList;
}
