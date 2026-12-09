<?php

namespace App\Console\Commands;

use App\Jobs\SendEventReminders as SendEventRemindersJob;
use Illuminate\Console\Command;

/** Runs the week-before reminder (App\Jobs\SendEventReminders) once, for today. Safe to rerun. */
class SendEventReminders extends Command
{
    protected $signature = 'lists:send-reminders';

    protected $description = 'Remind guests of lists whose date is a week away';

    public function handle(): int
    {
        $sent = app()->call([new SendEventRemindersJob, 'handle']);
        $this->info('Reminders sent: '.(is_int($sent) ? $sent : 0));

        return self::SUCCESS;
    }
}
