<?php

namespace App\Domain\Lists\Mail;

use App\Domain\Lists\MemberRole;
use App\Mail\Recipients\Follower;
use App\Mail\Recipients\FollowerDirectory;
use App\Models\ItemFollower;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use App\Push\NotificationType;
use App\Support\InboundMail\ReplySubject;

/**
 * An item's followers as the mail layer needs them: from `item_followers`, with membership and
 * owner-side from `list_members` (an owner row wins, as in ListViewer), and the new-message email
 * switch from `notification_preferences`. FollowerRecipientPolicy applies the rules on top.
 *
 * A deleted item still has followers: the notice that the owner removed a claimed item has to
 * reach its claimers.
 */
final class ListFollowerDirectory implements FollowerDirectory
{
    public function followersOf(ReplySubject $subject): iterable
    {
        $item = ListThreads::item($subject);
        if ($item === null) {
            return [];
        }

        $followers = ItemFollower::query()->where('item_id', $item->id)->with('user')->orderBy('id')->get();
        $userIds = $followers->pluck('user_id')->all();
        $rolesByUser = ListMember::query()
            ->where('list_id', $item->list_id)
            ->whereNull('removed_at')
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'role'])
            ->groupBy('user_id');

        $out = [];
        foreach ($followers as $follower) {
            $user = $follower->user;
            if ($user->email === '') {
                continue;
            }
            $rows = $rolesByUser->get($user->id, collect());

            $out[] = new Follower(
                userId: $user->id,
                email: $user->email,
                name: (string) $user->name,
                ownerSide: $rows->contains(fn (ListMember $m): bool => $m->role === MemberRole::Owner),
                muted: $follower->muted_at !== null,
                activeMember: $rows->isNotEmpty() && $user->canLogin(),
                wantsEmail: NotificationPreference::forUser($user)->wants(NotificationType::Messages, 'email'),
            );
        }

        return $out;
    }
}
