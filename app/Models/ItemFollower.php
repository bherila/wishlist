<?php

namespace App\Models;

use Database\Factories\ItemFollowerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $item_id
 * @property int $user_id
 * @property Carbon|null $muted_at
 * @property-read Item $item
 * @property-read User $user
 */
class ItemFollower extends Model
{
    /** @use HasFactory<ItemFollowerFactory> */
    use HasFactory;

    protected $fillable = ['item_id', 'user_id', 'muted_at'];

    protected function casts(): array
    {
        return ['muted_at' => 'datetime'];
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Follow an item, keeping an existing mute. Never touches the item. */
    public static function follow(Item $item, User $user): void
    {
        static::query()->firstOrCreate(['item_id' => $item->id, 'user_id' => $user->id]);
    }
}
