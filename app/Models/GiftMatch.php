<?php

namespace App\Models;

use App\Domain\Lists\MatchSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A proposed pairing of a guest's other gift with an item on the list: the item may be what
 * they already got. Guests only. Linking turns the gift into the giver's done claim on the item
 * (LinkGift); dismissing keeps it from being proposed again.
 *
 * @property string $id
 * @property string $gift_id
 * @property string $item_id
 * @property MatchSource $source
 * @property string|null $reason
 * @property int|null $proposed_by_id
 * @property Carbon|null $dismissed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Gift $gift
 * @property-read Item $item
 */
class GiftMatch extends Model
{
    use HasUlids;

    protected $fillable = ['gift_id', 'item_id', 'source', 'reason', 'proposed_by_id', 'dismissed_at'];

    protected function casts(): array
    {
        return ['source' => MatchSource::class, 'dismissed_at' => 'datetime'];
    }

    /** @return BelongsTo<Gift, $this> */
    public function gift(): BelongsTo
    {
        return $this->belongsTo(Gift::class);
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Matches still waiting for the giver, on items that still exist.
     *
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('dismissed_at')->whereHas('item', fn ($items) => $items->whereNull('amount_paid_cents'));
    }
}
