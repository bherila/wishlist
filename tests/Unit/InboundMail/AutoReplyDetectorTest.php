<?php

namespace Tests\Unit\InboundMail;

use App\Support\InboundMail\AutoReplyDetector;
use App\Support\InboundMail\InboundMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AutoReplyDetectorTest extends TestCase
{
    /**
     * @return array<string, array{string, ?string}>
     */
    public static function fixtures(): array
    {
        return [
            'auto-reply' => ['auto-reply.eml', 'auto-submitted'],
            'bounce' => ['bounce.eml', 'null-return-path'],
            'gmail reply' => ['gmail-reply.eml', null],
            'apple mail reply' => ['apple-mail-reply.eml', null],
            'outlook reply' => ['outlook-reply.eml', null],
        ];
    }

    #[DataProvider('fixtures')]
    public function test_it_tells_generated_mail_from_typed_mail(string $fixture, ?string $reason): void
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/InboundMail/'.$fixture);

        $this->assertSame($reason, (new AutoReplyDetector)->reason(new InboundMessage('test', $fixture, $raw)));
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function headers(): array
    {
        return [
            'auto-submitted: no is a person' => ['Auto-Submitted: no', null],
            'x-autorespond' => ['X-Autorespond: 1', 'x-autorespond'],
            'precedence auto_reply' => ['Precedence: auto_reply', 'precedence'],
            'precedence bulk alone is not enough' => ['Precedence: bulk', null],
            'multipart/report' => ['Content-Type: multipart/report; report-type=disposition-notification; boundary="b"', 'multipart-report'],
        ];
    }

    #[DataProvider('headers')]
    public function test_each_marker(string $header, ?string $reason): void
    {
        $raw = "From: pat@example.test\r\nTo: r-x@reply.example.test\r\n{$header}\r\nSubject: hi\r\n\r\n--b--\r\n";

        $this->assertSame($reason, (new AutoReplyDetector)->reason(new InboundMessage('test', 'x', $raw)));
    }
}
