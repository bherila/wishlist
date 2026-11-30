<?php

namespace App\Domain\Lists\Validation;

use App\Models\WishList;
use Illuminate\Validation\ValidationException;

final class ListOpen
{
    /** An archived list is read-only: no new items, edits, deletes, reorders or claims. */
    public static function ensure(WishList $list): void
    {
        if ($list->isArchived()) {
            throw ValidationException::withMessages(['list' => 'This list is archived.']);
        }
    }
}
