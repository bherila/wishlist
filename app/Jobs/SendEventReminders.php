<?php

namespace App\Jobs;

use App\Domain\Lists\AudiencePushPolicy;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\Projections\Projections;
use App\Domain\Lists\Push\EventReminderPush;
use App\Domain\Lists\StillMayRead;
use App\Mail\Data\EventReminderData;
use App\Mail\EventReminderMail;
use App\Mail\Outbound;
use App\Models\ListMember;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\WishList;
use App\Push\NotificationType;
use App\Push\SendsPush;
use Carbon\CarbonImmutable;

/**
 * The week-before reminder: for each open list whose `event_date` is DAYS_AHEAD days from today,
 * one email and/or one push to each joined guest who kept the reminder on for that channel.
 * Never to an owner: the owner side hears nothing from this job at all.
 *
 * Only a guest's copy may say "3 of 9 still available", and it gets that from the guest
 * projection (EventReminderPush, mailFor()), never from a count computed here.
 *
 * Idempotent per (list, user, date, channel): a sent-marker (NotificationDelivery, the date as
 * its mark) is written after each send, so running it twice in a day, or retrying after a failure
 * part-way through, never reminds anyone twice. Moving the date gives the new date its own reminder.
 * `lists:send-reminders` runs it daily from the scheduler.
 */
final class SendEventReminders
{
    public const DAYS_AHEAD = 7;

    public function __construct(public readonly ?string $today = null) {}

    public function handle(SendsPush $push): int
    {
        $eventDate = CarbonImmutable::parse($this->today ?? today()->toDateString())->addDays(self::DAYS_AHEAD)->toDateString();
        $sent = 0;

        $lists = WishList::query()->whereNull('archived_at')->whereDate('event_date', $eventDate)->orderBy('id')->get();
        foreach ($lists as $list) {
            foreach ($this->guests($list) as $guest) {
                $viewer = ListViewer::for($guest, $list);
                $preferences = NotificationPreference::forUser($guest);
                foreach (['email', 'push'] as $channel) {
                    if (! $preferences->wants(NotificationType::Reminders, $channel)
                        || NotificationDelivery::markFor(NotificationDelivery::REMINDER, $list->id, $guest, $channel) === $eventDate) {
                        continue;
                    }

                    if ($channel === 'email') {
                        Outbound::send(self::mailFor($viewer)->through([StillMayRead::of($guest, $list, MessageAudience::Guests)]));
                    } else {
                        // Guests-lane policy: refuses an owner even if one slipped into the list.
                        $push->toUsers([$guest], (new EventReminderPush($viewer))->toPushMessage(), new AudiencePushPolicy($list, MessageAudience::Guests));
                    }
                    NotificationDelivery::record(NotificationDelivery::REMINDER, $list->id, $guest, $channel, $eventDate);
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /** The reminder email for one viewer of the list, through that viewer's projection. */
    public static function mailFor(ListViewer $viewer): EventReminderMail
    {
        $list = $viewer->list;
        $card = Projections::for($viewer)->card();
        $owner = $card['owners'][0]['name'] ?? 'The owner';

        return new EventReminderMail(new EventReminderData(
            recipientEmail: $viewer->user->email,
            recipientName: $viewer->user->name,
            ownerName: is_string($owner) ? $owner : 'The owner',
            listTitle: $list->title,
            eventDateLabel: $list->event_date?->format('l, F j, Y') ?? 'next week',
            listUrl: route('lists.show', $list->id),
            settingsUrl: route('settings.notifications'),
            unitsOpen: $viewer->isGuest() && isset($card['available_count']) ? (int) $card['available_count'] : null,
            unitsWanted: $viewer->isGuest() && isset($card['total_quantity']) ? (int) $card['total_quantity'] : null,
        ));
    }

    /**
     * Joined guests with an account that can sign in (an owner row wins, as in ListViewer).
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

        return array_values(User::query()->whereIn('id', $ids)->orderBy('id')->get()
            ->filter(fn (User $user): bool => $user->canLogin() && ListViewer::for($user, $list)->isGuest())
            ->all());
    }
}
