<?php

namespace Tests\Unit\InboundMail;

use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\ReplyTextExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReplyTextExtractorTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function fixtures(): array
    {
        return [
            'gmail (text/plain, wrapped quote header)' => ['gmail-reply.eml', "I'm in for \$40 too. Sage it is!"],
            'apple mail (quoted-printable, Sent from my iPhone)' => ['apple-mail-reply.eml', 'Does anyone know if the 5.5 qt fits her oven? I can measure on Sunday.'],
            'outlook (html only, divRplyFwdMsg)' => ['outlook-reply.eml', "Morgan & I will wrap it.\nThanks all!"],
        ];
    }

    #[DataProvider('fixtures')]
    public function test_it_keeps_only_the_new_text_of_a_reply(string $fixture, string $expected): void
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/InboundMail/'.$fixture);
        $message = new InboundMessage('test', $fixture, str_replace('{{TOKEN}}', str_repeat('a', 26), $raw));

        $this->assertSame($expected, (new ReplyTextExtractor)->extract($message));
    }

    public function test_it_strips_outlook_plain_text_header_blocks_and_signatures(): void
    {
        $body = "Sounds good.\n\n-- \nPat\n\nFrom: Jordan\nSent: Monday\nTo: Pat\nSubject: Re: x";
        $this->assertSame('Sounds good.', (new ReplyTextExtractor)->stripQuoted($body));

        $outlook = "Works for me.\r\n\r\nFrom: Jordan via Wishlist <r-x@reply.example.test>\r\nSent: Monday, November 30, 2026 11:02 AM\r\nTo: Pat\r\nSubject: Re: Dutch oven\r\n\r\nCount me in";
        $this->assertSame('Works for me.', (new ReplyTextExtractor)->stripQuoted($outlook));

        $original = "Yes!\n-----Original Message-----\nFrom: Jordan";
        $this->assertSame('Yes!', (new ReplyTextExtractor)->stripQuoted($original));
    }

    public function test_a_from_line_that_is_not_a_header_block_is_kept(): void
    {
        $this->assertSame("Got it.\nFrom: the store on Main St, not online.", (new ReplyTextExtractor)->stripQuoted("Got it.\nFrom: the store on Main St, not online."));
    }

    public function test_it_caps_the_length_and_drops_control_characters(): void
    {
        $this->assertSame('abcde', (new ReplyTextExtractor(5))->stripQuoted("a\x00b\x07cdefgh"));
    }

    public function test_an_empty_or_quote_only_reply_is_null(): void
    {
        $this->assertNull((new ReplyTextExtractor)->stripQuoted("> only a quote\n>\n"));
        $this->assertNull((new ReplyTextExtractor)->stripQuoted("   \n\n"));
    }
}
