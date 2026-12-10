<?php

namespace Tests\Unit\InboundMail;

use App\Support\InboundMail\AutoReplyDetector;
use App\Support\InboundMail\Brevo\BrevoInboundItem;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\ReplyTextExtractor;
use PHPUnit\Framework\TestCase;
use ZBateson\MailMimeParser\Header\AddressHeader;

final class BrevoInboundItemTest extends TestCase
{
    private const TOKEN = 'abcdefghijklmnopqrstuvwxyz';

    public function test_the_documented_payload_becomes_a_message_the_pipeline_can_read(): void
    {
        $item = BrevoInboundItem::from($this->item());
        $message = $this->message($item);

        $this->assertSame('CAGmail0042+brevo@mail.example.test', $message->messageId());
        $this->assertSame('gary@example.test', $message->fromAddress());
        $this->assertSame('Re: Dutch oven · Birthday list', $message->subject());
        $this->assertSame(['r-'.self::TOKEN.'@reply.example.test'], $message->recipientAddresses());
        $this->assertSame(['r-'.self::TOKEN.'@reply.example.test'], $item->recipientAddresses());
        // Repeated headers keep their order, topmost first.
        $received = $message->headers('Received');
        $this->assertCount(2, $received);
        $this->assertStringStartsWith('from mail-relay.example.test', $received[0]);
        $this->assertSame('<gary@example.test>', $message->header('Return-Path'));
        // The body is rebuilt (Brevo's Content-Type lost its boundary) and reads back intact.
        $this->assertStringStartsWith('multipart/alternative; boundary="=_brevo_', (string) $message->header('Content-Type'));
        $this->assertSame("I'm in for \$40 too. Sage it is!", (new ReplyTextExtractor)->extract($message));
        $this->assertStringContainsString('Sage it is!', (string) $message->mime()->getHtmlContent());
        $this->assertSame($item->rawMessage(), BrevoInboundItem::from($this->item())->rawMessage(), 'the same item rebuilds to the same bytes');
    }

    public function test_nothing_in_the_payload_can_add_a_header_or_start_the_body(): void
    {
        $item = $this->item();
        $item['Subject'] = "Hi\r\nBcc: victim@example.test\r\n\r\nInjected body";
        $item['From'] = ['Name' => "Gary\r\nX-Injected: 1", 'Address' => "gary@example.test>\r\nX-Injected: 2"];
        $item['SentAtDate'] = "Mon, 30 Nov 2026 11:15:02 -0500\nX-Injected: 3";
        $item['Headers']["X-Evil\r\nX-Injected"] = '4';
        $item['Headers']['X-Folded'] = "one\r\nX-Injected: 5";
        $item['Headers']['Bad Name'] = 'spaces are not allowed in a field name';
        $item['Headers']['X-List'] = ['a', ['nested'], 7, 'b'];

        $message = $this->message(BrevoInboundItem::from($item));

        $this->assertSame([], $message->headers('X-Injected'));
        $this->assertSame([], $message->headers('Bcc'));
        $this->assertSame([], $message->headers('Bad Name'));
        $this->assertSame(['one X-Injected: 5'], $message->headers('X-Folded'));
        $this->assertSame(['a', 'b'], $message->headers('X-List'));
        $this->assertSame('gary@example.testx-injected2', $message->fromAddress());
        $this->assertSame('Hi Bcc: victim@example.test Injected body', $message->subject());
        $this->assertSame("I'm in for \$40 too. Sage it is!", (new ReplyTextExtractor)->extract($message));
    }

    public function test_delivery_and_mime_headers_from_the_original_are_not_copied(): void
    {
        $item = $this->item();
        $item['Headers']['Delivered-To'] = 'r-'.str_repeat('a', 26).'@reply.example.test';
        $item['Headers']['X-Original-To'] = 'someone@example.test';
        $item['Headers']['Content-Transfer-Encoding'] = 'quoted-printable';
        $item['Recipients'] = [['Name' => null, 'Address' => 'r-'.self::TOKEN.'@reply.example.test']];

        $message = $this->message(BrevoInboundItem::from($item));

        // Only the RCPT TO Brevo's MX accepted is a delivery address (as Mailbox objects here).
        $this->assertSame(['r-'.self::TOKEN.'@reply.example.test'], $message->headers('Delivered-To'));
        $this->assertSame([], $message->headers('X-Original-To'));
        $this->assertCount(1, $message->headers('Content-Type'));
        $this->assertCount(1, $message->headers('From'));
        $this->assertCount(1, $message->headers('Message-ID'));
    }

    public function test_names_and_subjects_outside_ascii_survive(): void
    {
        $item = $this->item();
        $item['From'] = ['Name' => 'Zoë "Z" Ångström', 'Address' => 'zoe@example.test'];
        $item['To'] = [['Name' => 'Ann "the" Owner', 'Address' => 'r-'.self::TOKEN.'@reply.example.test']];
        $item['Subject'] = 'Re: Crème brûlée torch · 生日 list';

        $message = $this->message(BrevoInboundItem::from($item));

        $this->assertSame('zoe@example.test', $message->fromAddress());
        $from = $message->mime()->getHeader('From');
        $this->assertInstanceOf(AddressHeader::class, $from);
        $this->assertSame('Zoë "Z" Ångström', $from->getPersonName());
        $this->assertSame('Re: Crème brûlée torch · 生日 list', $message->subject());
        $this->assertSame(['r-'.self::TOKEN.'@reply.example.test'], array_slice($message->recipientAddresses(), 0, 1));
    }

    public function test_the_source_id_is_brevos_uuid_then_the_message_id_then_the_item(): void
    {
        $item = $this->item();
        $item['Uuid'] = ['B-second', 'a-first'];
        $this->assertSame('uuid:a-first', BrevoInboundItem::from($item)->sourceId());

        $item['Uuid'] = [];
        $this->assertSame('mid:'.hash('sha256', 'cagmail0042+brevo@mail.example.test'), BrevoInboundItem::from($item)->sourceId());

        unset($item['MessageId']);
        $this->assertStringStartsWith('item:', BrevoInboundItem::from($item)->sourceId());
        // A blank Message-ID is no Message-ID: otherwise every such message shares one id.
        $item['MessageId'] = '  ';
        $this->assertStringStartsWith('item:', BrevoInboundItem::from($item)->sourceId());
        $this->assertLessThanOrEqual(191, strlen(BrevoInboundItem::from(['Uuid' => [str_repeat('x', 500)]])->sourceId()));
    }

    public function test_a_message_with_no_bodies_falls_back_to_brevos_extracted_text(): void
    {
        $item = $this->item();
        $item['RawTextBody'] = null;
        $item['RawHtmlBody'] = null;

        $this->assertSame("I'm in for \$40 too. Sage it is!", (new ReplyTextExtractor)->extract($this->message(BrevoInboundItem::from($item))));
        $item['RawTextBody'] = '';
        $item['RawHtmlBody'] = ' ';
        $this->assertSame("I'm in for \$40 too. Sage it is!", (new ReplyTextExtractor)->extract($this->message(BrevoInboundItem::from($item))));

        unset($item['ExtractedMarkdownMessage'], $item['From'], $item['Headers']);
        $message = $this->message(BrevoInboundItem::from($item));
        $this->assertNull($message->fromAddress());
        $this->assertNull((new ReplyTextExtractor)->extract($message));
    }

    public function test_a_report_keeps_its_type_so_it_is_recognised_as_automated(): void
    {
        $item = $this->item();
        $this->assertNull((new AutoReplyDetector)->reason($this->message(BrevoInboundItem::from($item))));

        // RFC 8098 section 9: a read receipt from the recipient's own address, no Auto-Submitted.
        $item['Headers']['Content-Type'] = 'multipart/report; report-type=disposition-notification; boundary="lost"';
        $message = $this->message(BrevoInboundItem::from($item));
        $this->assertStringStartsWith('multipart/report; boundary="=_brevo_', (string) $message->header('Content-Type'));
        $this->assertSame('multipart-report', (new AutoReplyDetector)->reason($message));
        $this->assertSame("I'm in for \$40 too. Sage it is!", (new ReplyTextExtractor)->extract($message));

        $item['Headers']['Content-Type'] = ['text/plain', ' Multipart/Report; report-type=delivery-status'];
        $this->assertSame('multipart-report', (new AutoReplyDetector)->reason($this->message(BrevoInboundItem::from($item))));
    }

    private function message(BrevoInboundItem $item): InboundMessage
    {
        return new InboundMessage('brevo', $item->sourceId(), $item->rawMessage());
    }

    /** @return array<string, mixed> */
    private function item(): array
    {
        $json = str_replace('{{TOKEN}}', self::TOKEN, (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/InboundMail/brevo-webhook.json'));
        /** @var array{items: list<array<string, mixed>>} $payload */
        $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $payload['items'][0];
    }
}
