<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something a list's owners already have ("Already have"), so guests do not buy it again.
 * Owners write it; every member of the list reads it; it cannot be claimed. Write only through
 * the AlreadyHave Actions (AddAlreadyHave, UpdateAlreadyHave, RemoveAlreadyHave).
 *
 * @property string $id
 * @property string $list_id
 * @property string $name
 * @property string|null $url
 * @property string|null $notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read WishList $list
 */
class AlreadyHave extends Model
{
    use HasUlids;

    protected $table = 'already_have';

    protected $fillable = ['list_id', 'name', 'url', 'notes'];

    /** @return BelongsTo<WishList, $this> */
    public function list(): BelongsTo
    {
        return $this->belongsTo(WishList::class, 'list_id');
    }
}
