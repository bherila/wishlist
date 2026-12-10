<?php

namespace App\Models;

use App\Domain\Lists\MemberRole;
use App\Domain\Lists\Occasion;
use Database\Factories\WishListFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A wish list. Read it only through App\Domain\Lists\ListViewer and its projections: owners
 * must never see claims or guests-audience messages.
 *
 * @property string $id
 * @property string $title
 * @property Occasion $occasion
 * @property Carbon|null $event_date
 * @property string|null $description
 * @property string|null $linked_url
 * @property Carbon|null $archived_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class WishList extends Model
{
    /** @use HasFactory<WishListFactory> */
    use HasFactory;

    use HasUlids;

    protected $table = 'wish_lists';

    protected $fillable = ['title', 'occasion', 'event_date', 'description', 'linked_url'];

    protected function casts(): array
    {
        return [
            'occasion' => Occasion::class,
            'event_date' => 'date',
            'archived_at' => 'datetime',
        ];
    }

    /** @return HasMany<ListMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(ListMember::class, 'list_id');
    }

    /** @return HasMany<ListMember, $this> */
    public function activeMembers(): HasMany
    {
        return $this->members()->whereNull('removed_at');
    }

    /** @return HasMany<ListMember, $this> */
    public function owners(): HasMany
    {
        return $this->activeMembers()->where('role', MemberRole::Owner->value);
    }

    /** @return HasMany<Item, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'list_id');
    }

    /** @return HasMany<AlreadyHave, $this> */
    public function alreadyHave(): HasMany
    {
        return $this->hasMany(AlreadyHave::class, 'list_id');
    }

    /** @return HasMany<ListEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ListEvent::class, 'list_id');
    }

    /**
     * Lists the user is an active, bound member of.
     *
     * @param  Builder<WishList>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereHas('activeMembers', fn (Builder $members) => $members->where('user_id', $user->id));
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
