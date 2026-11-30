<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Models\ListEvent;
use App\Models\User;
use App\Models\WishList;

/**
 * lists.get: the viewer's projection of a list (404 for a non-member). The first visit by an
 * invited member marks them joined.
 */
final class ShowList
{
    /** @return array<string, mixed> */
    public function handle(User $actor, WishList $list): array
    {
        $viewer = ListViewer::for($actor, $list)->mustSee();

        $member = $viewer->member;
        if ($member !== null && $member->joined_at === null) {
            $member->joined_at = now();
            $member->save();
            ListEvent::record(ListEventType::MemberJoined, $list->id, $actor, memberId: $member->id);
        }

        return Projections::for($viewer)->list();
    }
}
