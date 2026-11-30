<?php

namespace App\Models;

use App\Support\Mail\Audience;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One reply address's credential (App\Support\InboundMail\ReplyAddress).
 *
 * @property int $id
 * @property string $token_hash
 * @property string $subject_type
 * @property string $subject_id
 * @property int $recipient_user_id
 * @property Audience $audience
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $last_used_at
 */
class ReplyToken extends Model
{
    protected $fillable = [
        'token_hash',
        'subject_type',
        'subject_id',
        'recipient_user_id',
        'audience',
        'expires_at',
        'revoked_at',
        'last_used_at',
    ];

    protected $hidden = ['token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => Audience::class,
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
