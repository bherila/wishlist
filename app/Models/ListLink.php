<?php

namespace App\Models;

use BWH\Auth\Invitations\HasInviteLink;
use BWH\Auth\Invitations\StoredInviteLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A link an owner made to bring one guest onto a list, whoever opens it (App\Domain\Lists\Invitations\ListLinks).
 *
 * @property int $id
 * @property string $list_id
 * @property string|null $label the owner's own note of who it is for
 * @property int $created_by_id
 * @property int|null $member_id who joined with it
 * @property int $provider_link_id
 * @property string|null $code a bearer credential: never log it or return it to an agent
 * @property string|null $provider_url
 * @property string $status
 * @property Carbon $expires_at
 * @property Carbon|null $joined_at
 * @property-read WishList $list
 * @property-read User $creator
 */
class ListLink extends Model implements StoredInviteLink
{
    use HasInviteLink;

    protected function casts(): array
    {
        return ['joined_at' => 'datetime'];
    }

    /** @return BelongsTo<WishList, $this> */
    public function list(): BelongsTo
    {
        return $this->belongsTo(WishList::class, 'list_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /**
     * Links that still work, or were used by someone who is not on the list yet because they have
     * not signed in here since. After a month nobody is waiting any more.
     *
     * @param  Builder<ListLink>  $query
     * @return Builder<ListLink>
     */
    public function scopeUnclaimed(Builder $query): Builder
    {
        return $query->whereNull('joined_at')->whereIn('status', ['active', 'used', 'expired'])->where('expires_at', '>', now()->subDays(30));
    }
}
