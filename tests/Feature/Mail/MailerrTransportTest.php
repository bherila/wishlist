<?php

namespace Tests\Feature\Mail;

use App\Mail\MailerrTransport;
use App\Mail\Outbound;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tests\TestCase;

final class MailerrTransportTest extends TestCase
{
    /** @var list<array{url: string, headers: list<string>, body: array<string, mixed>}> */
    private array $requests = [];

    public function test_it_hands_over_the_finished_message(): void
    {
        $this->fakeMailerr(202);

        Mail::mailer('mailerr')->raw('Hello', fn (Message $message) => $message
            ->to('a@example.test')->cc('c@example.test')->bcc('hidden@example.test')
            ->returnPath('bounces@example.test')->subject('Hi'));

        $this->assertCount(1, $this->requests);
        $this->assertSame('https://mail.example.test/v1/messages', $this->requests[0]['url']);
        $this->assertContains('Authorization: Bearer test-key', $this->requests[0]['headers']);
        $body = $this->requests[0]['body'];
        $this->assertSame('hello@example.test', $body['from'], 'the author, not the return path');
        $this->assertSame(['a@example.test', 'c@example.test', 'hidden@example.test'], $body['to']);
        $this->assertIsString($body['raw']);
        $raw = (string) base64_decode($body['raw'], true);
        $this->assertStringContainsString('Subject: Hi', $raw);
        $this->assertStringNotContainsString('hidden@example.test', $raw);
    }

    public function test_a_lost_answer_is_asked_for_again_with_the_same_key(): void
    {
        $this->fakeMailerr(new MockResponse('', ['error' => 'connection reset']), 202);

        $this->send('a@example.test');

        $this->assertCount(2, $this->requests);
        $this->assertSame($this->key(0), $this->key(1));
    }

    public function test_followers_of_one_thread_message_do_not_share_a_key(): void
    {
        $this->fakeMailerr(202, 202, 202);

        $this->send('a@example.test');
        $this->send('b@example.test');
        $this->send('a@example.test');

        $this->assertNotSame($this->key(0), $this->key(1), 'the Message-ID is the same for both');
        $this->assertSame($this->key(0), $this->key(2));
    }

    public function test_a_refusal_is_not_repeated_and_names_the_reason_only(): void
    {
        $this->fakeMailerr(new MockResponse('{"error":{"code":"sender_not_allowed","message":"details"}}', ['http_code' => 403]));

        try {
            $this->send('a@example.test');
            $this->fail('The refusal went unnoticed.');
        } catch (TransportException $exception) {
            $this->assertSame('mailerr did not accept the message: 403 sender_not_allowed', $exception->getMessage());
        }
        $this->assertCount(1, $this->requests);
    }

    public function test_an_outage_is_reported_after_the_second_attempt(): void
    {
        $this->fakeMailerr(503, new MockResponse('<html>', ['http_code' => 502]));

        $this->expectException(TransportException::class);
        try {
            $this->send('a@example.test');
        } finally {
            $this->assertCount(2, $this->requests);
        }
    }

    public function test_it_is_a_mailer_with_its_own_queue(): void
    {
        config(['mail.default' => 'mailerr']);

        $this->assertTrue(Outbound::providerQueuesDelivery());
    }

    #[DataProvider('settings')]
    public function test_it_starts_only_with_safe_settings(?string $url, ?string $key, bool $works): void
    {
        config(['services.mailerr' => ['url' => $url, 'key' => $key]]);
        if (! $works) {
            $this->expectException(InvalidArgumentException::class);
        }

        $this->assertInstanceOf(MailerrTransport::class, Mail::mailer('mailerr')->getSymfonyTransport());
    }

    /** @return array<string, array{?string, ?string, bool}> */
    public static function settings(): array
    {
        return [
            'https' => ['https://mail.example.test', 'k', true],
            'this machine' => ['http://127.0.0.1:8025', 'k', true],
            'no key' => ['https://mail.example.test', null, false],
            'no url' => [null, 'k', false],
            'http elsewhere' => ['http://mail.example.test', 'k', false],
            'http elsewhere, disguised' => ['http://127.0.0.1.example.test', 'k', false],
            'http elsewhere, as a user' => ['http://localhost:80@example.test', 'k', false],
        ];
    }

    private function send(string $to): void
    {
        Mail::mailer('mailerr')->raw('Hello', function (Message $message) use ($to): void {
            $message->to($to)->subject('Hi');
            $message->getSymfonyMessage()->getHeaders()->addIdHeader('Message-ID', 'm.7@example.test');
        });
    }

    private function key(int $request): string
    {
        $keys = preg_grep('/^Idempotency-Key: [0-9a-f]{64}$/', $this->requests[$request]['headers']);
        $this->assertNotFalse($keys);
        $this->assertCount(1, $keys);

        return (string) reset($keys);
    }

    private function fakeMailerr(int|MockResponse ...$answers): void
    {
        $this->app->instance(HttpClientInterface::class, new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = [
                'url' => $url,
                'headers' => $options['headers'],
                'body' => json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR),
            ];
            $answer = array_shift($answers) ?? 202;

            return $answer instanceof MockResponse ? $answer : new MockResponse('{"id":"msg_1"}', ['http_code' => $answer]);
        }));
        config([
            'services.mailerr' => ['url' => 'https://mail.example.test/', 'key' => 'test-key'],
            'mail.from.address' => 'hello@example.test',
        ]);
        Mail::forgetMailers();
    }
}
