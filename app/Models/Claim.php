<?php

namespace App\Models;

use Database\Factories\ClaimFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Write claims only through App\Domain\Lists\Actions\ClaimItem (row-locked, never over-claimed)
 * and MarkClaimDone.
 *
 * @property int $id
 * @property string $item_id
 * @property int $user_id
 * @property bool $reimbursed
 * @property int $quantity
 * @property Carbon|null $done_at
 * @property Carbon $created_at
 * @property-read Item $item
 * @property-read User $user
 */
class Claim extends Model
{
    /** @use HasFactory<ClaimFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['item_id', 'user_id', 'quantity', 'done_at'];

    protected function casts(): array
    {
        return ['reimbursed' => 'boolean', 'quantity' => 'integer', 'done_at' => 'datetime'];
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
}
