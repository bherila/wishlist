<?php

namespace App\Domain\Lists\Mail;

use App\Models\Item;
use App\Support\InboundMail\ReplySubject;

/** The one kind of conversation a list has: an item's, keyed `item:<item id>` for reply tokens and threading. */
final class ListThreads
{
    public const SUBJECT_TYPE = 'item';

    public static function subject(Item|string $item): ReplySubject
    {
        return new ReplySubject(self::SUBJECT_TYPE, $item instanceof Item ? $item->id : $item);
    }

    /** The item a subject names, deleted ones included, or null. */
    public static function item(ReplySubject $subject): ?Item
    {
        if ($subject->type !== self::SUBJECT_TYPE) {
            return null;
        }

        return Item::withTrashed()->with('list')->find($subject->id);
    }
}
