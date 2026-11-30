<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The sent-marker of a scheduled notification: what `kind` last went to `user_id` over
 * `channel` about `subject_id` (a list), as `mark`. For the new-items digest the mark is the
 * last item id announced; for the week-before reminder it is the event date.
 *
 * Write it after the send succeeded and read it before sending, so a job that failed halfway
 * and is retried skips the people it already reached and tells the rest.
 *
 * @property int $id
 * @property string $kind
 * @property string $subject_id
 * @property int $user_id
 * @property string $channel
 * @property string $mark
 */
class NotificationDelivery extends Model
{
    public const NEW_ITEMS = 'new_items';

    public const REMINDER = 'reminder';

    protected $guarded = ['id'];

    public static function markFor(string $kind, string $subjectId, User $user, string $channel): ?string
    {
        $mark = self::query()
            ->where(['kind' => $kind, 'subject_id' => $subjectId, 'user_id' => $user->id, 'channel' => $channel])
            ->value('mark');

        return is_string($mark) ? $mark : null;
    }

    public static function record(string $kind, string $subjectId, User $user, string $channel, string $mark): void
    {
        self::query()->updateOrCreate(
            ['kind' => $kind, 'subject_id' => $subjectId, 'user_id' => $user->id, 'channel' => $channel],
            ['mark' => $mark],
        );
    }
}
