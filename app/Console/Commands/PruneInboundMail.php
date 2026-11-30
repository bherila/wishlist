<?php

namespace App\Console\Commands;

use App\Models\InboundEmail;
use App\Models\ReplyToken;
use App\Support\InboundMail\InboundStatus;
use Illuminate\Console\Command;

/**
 * Drops raw inbound messages after the raw retention (held ones expire with them),
 * deletes dedupe rows after the row retention, and deletes reply tokens long dead.
 */
class PruneInboundMail extends Command
{
    protected $signature = 'inbound-mail:prune';

    protected $description = 'Drop raw inbound messages and dead reply tokens past their retention';

    public function handle(): int
    {
        $rawCutoff = now()->subDays(max(1, (int) config('inbound-mail.raw_retention_days', 30)));
        $rowCutoff = now()->subDays(max(1, (int) config('inbound-mail.row_retention_days', 180)));

        $expired = InboundEmail::query()
            ->where('status', InboundStatus::Held)
            ->where('created_at', '<', $rawCutoff)
            ->update(['status' => InboundStatus::HeldExpired, 'processed_at' => now()]);

        $stripped = InboundEmail::query()
            ->whereNotNull('raw_message')
            ->where('created_at', '<', $rawCutoff)
            ->update(['raw_message' => null]);

        $deleted = InboundEmail::query()->where('created_at', '<', $rowCutoff)->delete();

        $tokens = ReplyToken::query()
            ->where(fn ($q) => $q->where('expires_at', '<', $rowCutoff)->orWhere('revoked_at', '<', $rowCutoff))
            ->delete();

        $this->line("Held expired: {$expired}; raw dropped: {$stripped}; rows deleted: {$deleted}; tokens deleted: {$tokens}.");

        return self::SUCCESS;
    }
}
