<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Something a guest got the list's owner that is not on the list ("other gifts"). Guests only:
 * an owner never reads it. Write only through the gift Actions (AddGift, UpdateGift, RemoveGift).
 *
 * @property string $id
 * @property string $list_id
 * @property int $user_id
 * @property int|null $recorded_by
 * @property string|null $recording_note
 * @property Carbon|null $confirmed_at
 * @property-read User|null $recorder
 * @property string|null $owned_match
 * @property string|null $owned_dismissed
 * @property string $name
 * @property string|null $notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read WishList $list
 * @property-read User $user
 */
class Gift extends Model
{
    use HasUlids;

    protected $fillable = ['recorded_by', 'recording_note', 'list_id', 'user_id', 'name', 'notes'];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime'];
    }

    /** @return BelongsTo<WishList, $this> */
    public function list(): BelongsTo
    {
        return $this->belongsTo(WishList::class, 'list_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<GiftMatch, $this> */
    public function matches(): HasMany
    {
        return $this->hasMany(GiftMatch::class);
    }
}
