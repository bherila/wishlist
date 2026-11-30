<?php

namespace App\Jobs;

use App\Domain\Lists\AudiencePushPolicy;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\Push\NewItemsPush;
use App\Mail\Data\NewItemsData;
use App\Mail\NewItemsMail;
use App\Models\Item;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\WishList;
use App\Push\NotificationType;
use App\Push\SendsPush;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * One digest of the items added to a list since its last one, to guests who turned on "new items
 * on shared lists" (email and push separately). Never to an owner. Item fields only.
 *
 * Unique per list until it starts: items added while it waits are dispatched into the same job
 * and dropped, and it picks them up. Items are ULIDs, so "since the last one" is "with an id
 * above the last one announced"; an item added after this job started gets a job of its own.
 */
final class AnnounceNewItems implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const DELAY_MINUTES = 10;

    /** Item names a digest lists by name; the rest are counted. */
    public const NAMED = 5;

    /** Without a marker (a new list, or a flushed cache), items added this recently count as new. */
    private const FALLBACK_HOURS = 1;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $listId) {}

    public function uniqueId(): string
    {
        return $this->listId;
    }

    public function handle(SendsPush $push): void
    {
        $list = WishList::query()->find($this->listId);
        if ($list === null || $list->isArchived()) {
            return;
        }

        $marker = 'new-items-announced:'.$list->id;
        $lastId = Cache::get($marker);
        $items = $list->items()
            ->when(is_string($lastId),
                fn ($q) => $q->where('id', '>', $lastId),
                fn ($q) => $q->where('created_at', '>=', now()->subHours(self::FALLBACK_HOURS)))
            ->orderBy('id')
            ->get();
        if ($items->isEmpty()) {
            return;
        }
        Cache::forever($marker, $items->last()->id);

        $guests = $this->guests($list);
        if ($guests === []) {
            return;
        }

        /** @var list<Item> $ordered */
        $ordered = $items->sortBy('position')->values()->all();
        $names = array_map(fn (Item $item): string => $item->name, $ordered);
        $ownerName = $list->owners()->whereNotNull('user_id')->with('user')->orderBy('id')->first()->user->name ?? 'The owner';

        foreach ($guests as $guest) {
            if (NotificationPreference::forUser($guest)->wants(NotificationType::NewItems, 'email')) {
                Mail::queue(new NewItemsMail(new NewItemsData(
                    recipientEmail: $guest->email,
                    recipientName: $guest->name,
                    ownerName: $ownerName,
                    listTitle: $list->title,
                    itemNames: array_slice($names, 0, self::NAMED),
                    moreCount: max(0, count($names) - self::NAMED),
                    listUrl: route('lists.show', $list->id),
                    settingsUrl: route('settings.notifications'),
                )));
            }
        }

        // Guests-lane policy: refuses an owner even if one slipped into the list.
        $push->toUsers($guests, (new NewItemsPush($list, $ordered))->toPushMessage(), new AudiencePushPolicy($list, MessageAudience::Guests));
    }

    /**
     * Joined guests (an owner row wins, as in ListViewer). People who never opened their
     * invitation get nothing.
     *
     * @return list<User>
     */
    private function guests(WishList $list): array
    {
        $ids = ListMember::query()
            ->where('list_id', $list->id)
            ->where('role', MemberRole::Guest->value)
            ->whereNull('removed_at')
            ->whereNotNull('user_id')
            ->whereNotNull('joined_at')
            ->pluck('user_id');

        return array_values(User::query()->whereIn('id', $ids)->whereNull('disabled_at')->orderBy('id')->get()
            ->filter(fn (User $user): bool => ListViewer::for($user, $list)->isGuest())
            ->all());
    }
}
