<?php

namespace Tests\Feature\Mail;

use App\Mail\Outbound;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\TestCase;

/** Outbound: straight to a provider that queues delivery itself (Brevo), else through our queue. */
final class OutboundTest extends TestCase
{
    public function test_a_mailer_without_its_own_delivery_queue_is_queued_here(): void
    {
        config(['mail.default' => 'smtp']);
        Mail::fake();

        Outbound::send(new OutboundProbeMail);

        Mail::assertQueued(OutboundProbeMail::class);
        Mail::assertNothingSent();
    }

    public function test_brevo_is_handed_the_message_at_once(): void
    {
        $requests = $this->fakeBrevo(201);

        Queue::fake();
        Outbound::send(new OutboundProbeMail);

        $this->assertCount(1, $requests->getArrayCopy());
        Queue::assertNothingPushed();
    }

    public function test_a_brevo_refusal_falls_back_to_the_queue_instead_of_losing_the_message(): void
    {
        $requests = $this->fakeBrevo(500);

        Queue::fake();
        Outbound::send(new OutboundProbeMail);

        $this->assertCount(1, $requests->getArrayCopy());
        Queue::assertPushed(SendQueuedMailable::class, 1);
    }

    /** Every message the application sends goes through Outbound, so the choice above is made in one place. */
    public function test_no_application_code_sends_or_queues_mail_except_through_outbound(): void
    {
        $offenders = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            if ($file->getRealPath() === (new \ReflectionClass(Outbound::class))->getFileName()) {
                continue;
            }
            if (preg_match('/Mail::(queue|send|sendNow|later|to|cc|bcc|mailer)\s*\(|->(queue|later)\s*\(\s*new\s/', $file->getContents()) === 1) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, "Send application mail with App\\Mail\\Outbound::send():\n".implode("\n", $offenders));
    }

    /** @return \ArrayObject<int, string> the URLs Brevo's API was called with */
    private function fakeBrevo(int $status): \ArrayObject
    {
        $requests = new \ArrayObject;
        $this->app->instance(HttpClientInterface::class, new MockHttpClient(function (string $method, string $url) use ($requests, $status): MockResponse {
            $requests->append($url);

            return new MockResponse($status === 201 ? '{"messageId":"<id@example.test>"}' : '{"code":"internal_error","message":"down"}', ['http_code' => $status]);
        }));
        config(['mail.default' => 'brevo', 'services.brevo.key' => 'test-brevo-key', 'mail.from.address' => 'hello@example.test']);
        Mail::forgetMailers();

        return $requests;
    }
}

final class OutboundProbeMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->to('person@example.test');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Probe');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>Probe</p>');
    }
}
