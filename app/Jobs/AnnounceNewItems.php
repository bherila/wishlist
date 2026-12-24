<?php

namespace App\Jobs;

use App\Domain\Lists\AudiencePushPolicy;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\Push\NewItemsPush;
use App\Domain\Lists\StillMayRead;
use App\Mail\Data\NewItemsData;
use App\Mail\NewItemsMail;
use App\Mail\Outbound;
use App\Models\Item;
use App\Models\ListMember;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\WishList;
use App\Push\NotificationType;
use App\Push\SendsPush;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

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

        // The list's marker is only the floor: it moves after every guest has been handled, and
        // each guest's own sent-marker (NotificationDelivery) says what they have already been
        // told, so a retry after a failure part-way through tells the rest and nobody twice.
        $marker = 'new-items-announced:'.$list->id;
        $floor = Cache::get($marker);
        $items = $list->items()
            ->when(is_string($floor),
                fn ($q) => $q->where('id', '>', $floor),
                fn ($q) => $q->where('created_at', '>=', now()->subHours(self::FALLBACK_HOURS)))
            ->orderBy('id')
            ->get();
        if ($items->isEmpty()) {
            return;
        }

        $guests = $this->guests($list);
        $ownerName = $list->owners()->whereNotNull('user_id')->with('user')->orderBy('id')->first()->user->name ?? 'The owner';
        // Guests-lane policy: refuses an owner even if one slipped into the list.
        $policy = new AudiencePushPolicy($list, MessageAudience::Guests);

        foreach ($guests as $guest) {
            $preferences = NotificationPreference::forUser($guest);
            foreach (['email', 'push'] as $channel) {
                if (! $preferences->wants(NotificationType::NewItems, $channel)) {
                    continue;
                }
                $told = NotificationDelivery::markFor(NotificationDelivery::NEW_ITEMS, $list->id, $guest, $channel);
                /** @var list<Item> $fresh */
                $fresh = array_values($items->filter(fn (Item $item): bool => $told === null || strcmp($item->id, $told) > 0)->all());
                if ($fresh === []) {
                    continue;
                }

                usort($fresh, fn (Item $a, Item $b): int => $a->position <=> $b->position);
                if ($channel === 'email') {
                    $names = array_map(fn (Item $item): string => $item->name, $fresh);
                    Outbound::send((new NewItemsMail(new NewItemsData(
                        recipientEmail: $guest->email,
                        recipientName: $guest->name,
                        ownerName: $ownerName,
                        listTitle: $list->title,
                        itemNames: array_slice($names, 0, self::NAMED),
                        moreCount: max(0, count($names) - self::NAMED),
                        listUrl: route('lists.show', $list->id),
                        settingsUrl: route('settings.notifications'),
                    )))->through([StillMayRead::of($guest, $list, MessageAudience::Guests)]));
                } else {
                    $push->toUsers([$guest], (new NewItemsPush($list, $fresh))->toPushMessage(), $policy);
                }

                // Written only once the send above returned: a throw leaves it, and the retry resends.
                NotificationDelivery::record(NotificationDelivery::NEW_ITEMS, $list->id, $guest, $channel, $items->last()->id);
            }
        }

        Cache::forever($marker, $items->last()->id);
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
