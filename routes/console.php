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

// The duplicate check's mailbox (config/duplicate_check.php): apply answers guests' own AI
// clients submitted, and drop expired requests.
Schedule::command('genai:mcp:deliver')->everyMinute()->withoutOverlapping(10);
Schedule::command('genai:mcp:prune')->daily()->withoutOverlapping(10);
