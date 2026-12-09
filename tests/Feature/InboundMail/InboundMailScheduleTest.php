<?php

namespace Tests\Feature\InboundMail;

use App\Support\InboundMail\Contracts\InboundMailSource;
use App\Support\InboundMail\Sources\BrevoInboundSource;
use App\Support\InboundMail\Sources\ImapSource;
use App\Support\InboundMail\Sources\NullSource;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

final class InboundMailScheduleTest extends TestCase
{
    public function test_the_poller_runs_every_minute_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'inbound-mail:poll'));

        $this->assertCount(1, $events);
        $event = $events->sole();
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_the_mailbox_key_wins_and_the_folder_key_is_still_accepted(): void
    {
        $config = require base_path('config/inbound-mail.php');
        $this->assertSame('INBOX', $config['imap']['folder']);

        putenv('MAIL_INBOUND_IMAP_FOLDER=Legacy');
        $config = require base_path('config/inbound-mail.php');
        $this->assertSame('Legacy', $config['imap']['folder']);

        putenv('MAIL_INBOUND_IMAP_MAILBOX=Replies');
        $config = require base_path('config/inbound-mail.php');
        $this->assertSame('Replies', $config['imap']['folder']);

        putenv('MAIL_INBOUND_IMAP_FOLDER');
        putenv('MAIL_INBOUND_IMAP_MAILBOX');
    }

    public function test_the_driver_is_chosen_from_config_and_an_unconfigured_poll_is_a_no_op(): void
    {
        config(['inbound-mail.driver' => 'imap', 'inbound-mail.imap.host' => null]);
        $this->app->forgetInstance(InboundMailSource::class);
        $source = app(InboundMailSource::class);
        $this->assertInstanceOf(ImapSource::class, $source);
        $this->assertFalse($source->configured());
        $command = $this->artisan('inbound-mail:poll');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutput('Inbound mail is not configured; nothing to poll.')->assertSuccessful();

        config(['inbound-mail.driver' => 'null']);
        $this->assertInstanceOf(NullSource::class, app(InboundMailSource::class));
    }

    public function test_the_poll_does_nothing_for_a_push_source(): void
    {
        // Even with a mailbox configured: Brevo pushes, so the scheduler must not touch IMAP.
        config(['inbound-mail.driver' => 'brevo', 'inbound-mail.imap.host' => 'imap.example.test']);
        $this->assertInstanceOf(BrevoInboundSource::class, app(InboundMailSource::class));

        $command = $this->artisan('inbound-mail:poll');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutput('Inbound mail arrives by webhook (brevo); nothing to poll.')->assertSuccessful();
    }

    public function test_the_source_key_wins_and_the_driver_key_is_still_accepted(): void
    {
        $this->assertSame('imap', (require base_path('config/inbound-mail.php'))['driver']);

        putenv('MAIL_INBOUND_DRIVER=brevo');
        try {
            $this->assertSame('brevo', (require base_path('config/inbound-mail.php'))['driver']);
            putenv('MAIL_INBOUND_SOURCE=imap');
            $this->assertSame('imap', (require base_path('config/inbound-mail.php'))['driver']);
        } finally {
            putenv('MAIL_INBOUND_DRIVER');
            putenv('MAIL_INBOUND_SOURCE');
        }
    }
}
