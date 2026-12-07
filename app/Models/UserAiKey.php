<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A person's own model key for the duplicate check. Encrypted at rest, never returned.
 *
 * @property int $user_id
 * @property string $provider anthropic, gemini or bedrock
 * @property string $api_key
 * @property string|null $model
 * @property string|null $region bedrock only
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class UserAiKey extends Model
{
    public const array PROVIDERS = ['anthropic', 'gemini', 'bedrock'];

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = ['user_id', 'provider', 'api_key', 'model', 'region'];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return ['api_key' => 'encrypted'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array{provider: string, model: string|null, region: string|null, key_ends_with: string, updated_at: string} */
    public function summary(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model,
            'region' => $this->region,
            'key_ends_with' => mb_substr($this->api_key, -4),
            'updated_at' => $this->updated_at->toJSON(),
        ];
    }
}
