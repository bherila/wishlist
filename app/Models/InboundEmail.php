<?php

namespace App\Models;

use App\Support\InboundMail\InboundStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One message the inbound pipeline has seen: its dedupe keys, what happened to it, and
 * (for the raw retention window) the raw message.
 *
 * @property int $id
 * @property string $source
 * @property string $source_id
 * @property string|null $message_id_hash
 * @property string|null $message_id
 * @property string|null $from_address
 * @property string|null $subject
 * @property int|null $reply_token_id
 * @property InboundStatus $status
 * @property string|null $status_reason
 * @property string|null $raw_message base64 of the raw message (it may hold bytes that are not UTF-8)
 * @property Carbon $received_at
 * @property Carbon|null $processed_at
 * @property Carbon $created_at
 */
class InboundEmail extends Model
{
    protected $fillable = [
        'source',
        'source_id',
        'message_id_hash',
        'message_id',
        'from_address',
        'subject',
        'reply_token_id',
        'status',
        'status_reason',
        'raw_message',
        'received_at',
        'processed_at',
    ];

    protected $hidden = ['raw_message'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InboundStatus::class,
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * Raw mail is bytes, not text: an 8bit part can hold any encoding, and a UTF-8 column
     * would refuse it. Stored base64 so every message can be recorded.
     */
    public static function encodeRaw(string $raw): string
    {
        return base64_encode($raw);
    }

    /** The raw message, or null once pruned. */
    public function rawMessage(): ?string
    {
        if ($this->raw_message === null) {
            return null;
        }

        $raw = base64_decode($this->raw_message, true);

        return $raw === false ? null : $raw;
    }

    /**
     * @return BelongsTo<ReplyToken, $this>
     */
    public function replyToken(): BelongsTo
    {
        return $this->belongsTo(ReplyToken::class);
    }
}
