<?php

namespace App\Models;

use Database\Factories\ItemFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An item on a list. Claims and messages hang off it, but must never change its updated_at
 * (an owner could infer a claim from it): there is deliberately no `$touches` here or on them.
 *
 * @property string $id
 * @property string $list_id
 * @property string $name
 * @property string|null $url
 * @property int|null $price_estimate_cents
 * @property int|null $amount_paid_cents
 * @property string|null $purchase_notes
 * @property string $currency
 * @property string|null $notes
 * @property list<array{name: string, value: string, flexible?: bool}>|null $specs
 * @property list<array{name: string, url?: string|null, price_estimate_cents?: int|null, notes?: string|null}>|null $options other ways to get it; any one will do
 * @property string $priority high, normal or low
 * @property string|null $substitutes exact_only, similar_ok, or null when not said
 * @property int $quantity
 * @property int $position
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property-read WishList $list
 */
class Item extends Model
{
    /** @use HasFactory<ItemFactory> */
    use HasFactory;

    use HasUlids;
    use SoftDeletes;

    protected $fillable = ['name', 'url', 'price_estimate_cents', 'currency', 'notes', 'specs', 'options', 'priority', 'substitutes', 'quantity', 'position', 'amount_paid_cents', 'purchase_notes'];

    protected $attributes = [
        'currency' => 'USD',
        'priority' => 'normal',
        'quantity' => 1,
        'position' => 0,
    ];

    protected function casts(): array
    {
        return [
            'price_estimate_cents' => 'integer',
            'specs' => 'array',
            'options' => 'array',
            'amount_paid_cents' => 'integer',
            'quantity' => 'integer',
            'position' => 'integer',
        ];
    }

    /** @return BelongsTo<WishList, $this> */
    public function list(): BelongsTo
    {
        return $this->belongsTo(WishList::class, 'list_id');
    }

    /** @return HasMany<Claim, $this> */
    public function claims(): HasMany
    {
        return $this->hasMany(Claim::class);
    }

    /** @return HasMany<ItemMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ItemMessage::class);
    }

    /** @return HasMany<ItemFollower, $this> */
    public function followers(): HasMany
    {
        return $this->hasMany(ItemFollower::class);
    }
}
