<?php

namespace App\Models;

use App\Domain\Lists\ListEventType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only audit row. Never exposed to owners. Updates are refused.
 *
 * @property int $id
 * @property string $list_id
 * @property string|null $item_id
 * @property int|null $actor_id
 * @property int|null $member_id
 * @property ListEventType $type
 * @property array<string, mixed>|null $data
 * @property Carbon $created_at
 */
class ListEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['list_id', 'item_id', 'actor_id', 'member_id', 'type', 'data'];

    protected function casts(): array
    {
        return [
            'type' => ListEventType::class,
            'data' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('list_events is append-only.');
        });
    }

    /** @param  array<string, mixed>|null  $data */
    public static function record(ListEventType $type, string $listId, ?User $actor = null, ?string $itemId = null, ?int $memberId = null, ?array $data = null): self
    {
        return static::query()->create([
            'list_id' => $listId,
            'item_id' => $itemId,
            'actor_id' => $actor?->id,
            'member_id' => $memberId,
            'type' => $type,
            'data' => $data,
        ]);
    }

    /** @return BelongsTo<WishList, $this> */
    public function list(): BelongsTo
    {
        return $this->belongsTo(WishList::class, 'list_id');
    }
}
