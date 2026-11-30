<?php

namespace App\Models;

use App\Push\NotificationType;
use Illuminate\Database\Eloquent\Model;

/**
 * Per-user email and push switches for each NotificationType. A user with no row has
 * the column defaults (see the migration).
 *
 * @property int $user_id
 */
class NotificationPreference extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        $casts = [];
        foreach (NotificationType::cases() as $type) {
            $casts[$type->emailColumn()] = 'boolean';
            $casts[$type->pushColumn()] = 'boolean';
        }

        return $casts;
    }

    public static function forUser(User $user): self
    {
        return self::query()->firstOrCreate(['user_id' => $user->id])->refresh();
    }

    public function wants(NotificationType $type, string $channel): bool
    {
        $column = $channel === 'push' ? $type->pushColumn() : $type->emailColumn();

        return (bool) $this->getAttribute($column);
    }

    /** @return array<string, array{email: bool, push: bool}> */
    public function toMatrix(): array
    {
        $out = [];
        foreach (NotificationType::cases() as $type) {
            $out[$type->value] = [
                'email' => $this->wants($type, 'email'),
                'push' => $this->wants($type, 'push'),
            ];
        }

        return $out;
    }
}
