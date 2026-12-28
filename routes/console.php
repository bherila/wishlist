<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Reply-by-email (docs/MAIL.md): poll the inbound mailbox every minute, one run at a time.
Schedule::command('inbound-mail:poll')->everyMinute()->withoutOverlapping(10);
Schedule::command('inbound-mail:prune')->daily();

// The week-before reminder (docs/DOMAIN.md): once a day, to guests of lists dated a week out.
// Idempotent per (list, guest, date), so a rerun or an overlap reminds nobody twice.
Schedule::command('lists:send-reminders')->dailyAt('16:00')->withoutOverlapping(60);

// The duplicate check's mailbox (config/duplicate_check.php): apply answers guests' own AI
// clients submitted, and drop expired requests.
Schedule::command('genai:mcp:deliver')->everyMinute()->withoutOverlapping(10);
Schedule::command('genai:mcp:prune')->daily()->withoutOverlapping(10);

// Keep refresh-token reuse evidence until every token in its family has expired.
Schedule::command('bherila-auth:prune-refresh-token-families')->daily()->withoutOverlapping(10);

// Moves accounts here when two accounts of one person are merged at the identity provider.
Schedule::command('bherila-auth:consume-identity-merges')->everyFiveMinutes()->withoutOverlapping(30)->runInBackground();
