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
    /** The largest (and default) number of messages in one page of messages(). */
    public const MESSAGE_PAGE = 100;

    /** @return array<string, mixed> */
    public function list(): array;

    /** @return array<string, mixed> */
    public function card(): array;

    /** @return array<string, mixed> */
    public function item(Item $item): array;

    /**
     * The newest window of the item's conversation that the viewer may read, oldest first. With
     * `$before` (a message id from an earlier page's `next_cursor`), the window just before that
     * message. `next_cursor` is null when nothing older is left.
     *
     * @return array{messages: array<int, array<string, mixed>>, next_cursor: string|null}
     */
    public function messages(Item $item, ?string $before = null, int $limit = self::MESSAGE_PAGE): array;

    /** @return array<string, mixed> */
    public function message(ItemMessage $message): array;

    /** @return array<int, array<string, mixed>> */
    public function members(): array;

    /** @return array<string, mixed> */
    public function member(ListMember $member): array;

    public function wishList(): WishList;
}
