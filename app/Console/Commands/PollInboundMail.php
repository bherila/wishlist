<?php

namespace App\Console\Commands;

use App\Support\InboundMail\Contracts\InboundMailSource;
use App\Support\InboundMail\Contracts\PushInboundSource;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\Sources\ImapSource;
use App\Support\InboundMail\Sources\NullSource;
use Illuminate\Console\Command;
use Throwable;

/** Reads new replies from the inbound source and runs each through the pipeline. */
class PollInboundMail extends Command
{
    protected $signature = 'inbound-mail:poll {--limit= : Messages to read this run}';

    protected $description = 'Fetch email replies from the inbound mailbox and post them';

    public function handle(InboundMailSource $source, InboundPipeline $pipeline): int
    {
        if ($source instanceof NullSource || ($source instanceof ImapSource && ! $source->configured())) {
            $this->line('Inbound mail is not configured; nothing to poll.');

            return self::SUCCESS;
        }
        if ($source instanceof PushInboundSource) {
            $this->line('Inbound mail arrives by webhook ('.$source->name().'); nothing to poll.');

            return self::SUCCESS;
        }

        $limit = (int) ($this->option('limit') ?: config('inbound-mail.batch_size', 50));
        $counts = [];

        try {
            foreach ($source->fetch(max(1, min($limit, 500))) as $message) {
                try {
                    $status = $pipeline->process($message);
                } catch (Throwable $e) {
                    // Left in place for the next run; the rest of the batch still goes through.
                    report($e);
                    $counts['error'] = ($counts['error'] ?? 0) + 1;

                    continue;
                }
                $counts[$status->value] = ($counts[$status->value] ?? 0) + 1;
                $source->markProcessed($message);
            }
        } catch (Throwable $e) {
            report($e);
            $this->error('Inbound poll failed: '.$e::class);

            return self::FAILURE;
        } finally {
            $source->close();
        }

        ksort($counts);
        $this->line($counts === [] ? 'No new messages.' : collect($counts)->map(fn (int $n, string $s): string => "{$s}: {$n}")->implode(', '));

        return self::SUCCESS;
    }
}
