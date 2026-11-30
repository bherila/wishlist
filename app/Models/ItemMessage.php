<?php

namespace App\Models;

use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageSource;
use Database\Factories\ItemMessageFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Post only through App\Domain\Lists\Actions\PostMessage (audience rules, followers, events).
 *
 * @property string $id
 * @property string $item_id
 * @property int|null $author_id
 * @property MessageAudience $audience
 * @property string $body
 * @property MessageSource $source
 * @property string|null $email_message_id
 * @property Carbon $created_at
 * @property-read Item $item
 * @property-read User|null $author
 */
class ItemMessage extends Model
{
    /** @use HasFactory<ItemMessageFactory> */
    use HasFactory;

    use HasUlids;

    public const UPDATED_AT = null;

    protected $fillable = ['item_id', 'author_id', 'audience', 'body', 'source', 'email_message_id'];

    protected function casts(): array
    {
        return [
            'audience' => MessageAudience::class,
            'source' => MessageSource::class,
        ];
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
