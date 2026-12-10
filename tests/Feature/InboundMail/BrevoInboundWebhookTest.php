<?php

namespace Tests\Feature\InboundMail;

use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageSource;
use App\Http\Middleware\VerifyBrevoInboundToken;
use App\Mail\HeldReplyMail;
use App\Mail\ThreadMessageMail;
use App\Models\InboundEmail;
use App\Models\ItemFollower;
use App\Models\ItemMessage;
use App\Support\InboundMail\InboundStatus;
use App\Support\InboundMail\ReplyAddress;
use ArrayObject;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Lists\WiringTestCase;

/**
 * POST /api/inbound-mail/brevo end to end: a guest posts on the web, the thread email
 * carries a reply address, Brevo's inbound parsing posts the reply as JSON, and it lands
 * through the domain's own PostMessage action, exactly as the web composer's does.
 */
final class BrevoInboundWebhookTest extends WiringTestCase
{
    private const TOKEN = 'brevo-inbound-test-token-0123456789';

    private const URL = '/api/inbound-mail/brevo';

    private string $replyToken;

    /** Makes recording an inbound message throw, as an unavailable database would. */
    private bool $failRecording = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'inbound-mail.brevo.token' => self::TOKEN,
            'inbound-mail.brevo.trusted_authserv_id' => null,
            'inbound-mail.driver' => 'imap',
        ]);
        foreach ([$this->owner, $this->guest, $this->otherGuest] as $user) {
            ItemFollower::follow($this->item, $user);
        }

        Mail::fake();
        app(PostMessage::class)->handle($this->guest, $this->item, ['body' => 'Sage or navy?']);
        $email = Mail::queued(ThreadMessageMail::class, fn (ThreadMessageMail $m): bool => $m->hasTo('gary@example.test'))->last();
        $this->assertInstanceOf(ThreadMessageMail::class, $email);
        $this->replyToken = (string) ReplyAddress::tokenFrom((string) $email->recipient->replyAddress);
        $this->assertNotSame('', $this->replyToken);
        Mail::fake();
    }

    public function test_the_endpoint_does_not_exist_until_a_token_is_configured(): void
    {
        config(['inbound-mail.brevo.token' => null]);
        $this->deliver($this->payload())->assertNotFound();

        config(['inbound-mail.brevo.token' => '  ']);
        $this->deliver($this->payload())->assertNotFound();

        $this->assertSame(0, InboundEmail::query()->count());
    }

    public function test_a_missing_or_wrong_token_is_refused(): void
    {
        $this->postJson(self::URL, $this->payload())->assertUnauthorized();
        $this->deliver($this->payload(), 'Bearer '.self::TOKEN.'x')->assertUnauthorized();
        $this->deliver($this->payload(), 'Bearer '.substr(self::TOKEN, 0, -1))->assertUnauthorized();
        $this->postJson(self::URL.'?token=wrong', $this->payload())->assertUnauthorized();
        $this->postJson(self::URL.'?token[]='.self::TOKEN, $this->payload())->assertUnauthorized();
        $this->assertSame(0, InboundEmail::query()->count());

        // The query-string form is accepted too, for a webhook that cannot send a header.
        $this->postJson(self::URL.'?token='.self::TOKEN, $this->payload())->assertOk()->assertJsonPath('statuses.posted', 1);
    }

    public function test_the_body_is_not_normalized_before_the_token_and_size_guard_runs(): void
    {
        // Laravel's global TrimStrings and ConvertEmptyStringsToNull walk the whole decoded
        // body before route middleware. Observe the request as the guard receives it.
        /** @var ArrayObject<int, array{mixed, mixed}> $seen */
        $seen = new ArrayObject;
        $this->app->bind(VerifyBrevoInboundToken::class, fn (): object => new class($seen)
        {
            /** @param  ArrayObject<int, array{mixed, mixed}>  $seen */
            public function __construct(private ArrayObject $seen) {}

            /** @param  Closure(Request): Response  $next */
            public function handle(Request $request, Closure $next): Response
            {
                $this->seen[] = [$request->input('items.0.Subject'), $request->input('items.0.ExtractedMarkdownMessage')];

                return (new VerifyBrevoInboundToken)->handle($request, $next);
            }
        });
        $payload = ['items' => [$this->item(['Subject' => '  Re: Dutch oven  ', 'ExtractedMarkdownMessage' => ''])]];

        $this->deliver($payload, 'Bearer wrong')->assertUnauthorized();
        $this->deliver($payload)->assertOk()->assertJsonPath('statuses.posted', 1);

        $this->assertSame([['  Re: Dutch oven  ', ''], ['  Re: Dutch oven  ', '']], $seen->getArrayCopy());
    }

    public function test_a_reply_posts_through_the_same_action_as_the_web_composer(): void
    {
        $this->deliver($this->payload())
            ->assertOk()
            ->assertExactJson(['statuses' => ['posted' => 1], 'ignored' => 0, 'failed' => 0]);

        $reply = ItemMessage::query()->where('source', MessageSource::Email->value)->sole();
        $this->assertSame($this->otherGuest->id, $reply->author_id);
        $this->assertSame(MessageAudience::Guests, $reply->audience);
        $this->assertSame("I'm in for \$40 too. Sage it is!", $reply->body);
        $this->assertSame('CAGmail0042+brevo@mail.example.test', $reply->email_message_id);

        $row = InboundEmail::query()->sole();
        $this->assertSame('brevo', $row->source);
        $this->assertSame('uuid:6f1c2a4e-8d3b-4c2f-9a51-0b7e5d9c1a11', $row->source_id);
        $this->assertSame(InboundStatus::Posted, $row->status);
        $this->assertSame('gary@example.test', $row->from_address);

        // Like any message, it notifies the conversation: the first author hears of it.
        $this->assertTrue(Mail::queued(ThreadMessageMail::class, fn (ThreadMessageMail $m): bool => $m->hasTo('gwen@example.test'))->isNotEmpty());
    }

    public function test_mail_for_another_application_on_the_same_brevo_account_is_ignored_and_never_stored(): void
    {
        $ours = $this->item();
        $theirs = $this->item([
            'Uuid' => ['00000000-0000-4000-8000-000000000001'],
            'MessageId' => '<other-app@mail.example.test>',
            'To' => [['Name' => 'Support', 'Address' => 'support@inbound.other.example.test']],
            'Recipients' => ['support@inbound.other.example.test'],
        ]);
        // A token-shaped address on a domain that is not ours is not ours either.
        $lookalike = $this->item([
            'Uuid' => ['00000000-0000-4000-8000-000000000002'],
            'MessageId' => '<lookalike@mail.example.test>',
            'To' => [['Name' => null, 'Address' => 'r-'.$this->replyToken.'@reply.other.example.test']],
            'Recipients' => ['r-'.$this->replyToken.'@reply.other.example.test'],
        ]);

        $this->deliver(['items' => [$theirs, $ours, $lookalike]])
            ->assertOk()
            ->assertExactJson(['statuses' => ['posted' => 1], 'ignored' => 2, 'failed' => 0]);

        $this->assertSame(['uuid:6f1c2a4e-8d3b-4c2f-9a51-0b7e5d9c1a11'], InboundEmail::query()->pluck('source_id')->all());
    }

    public function test_a_reply_addressed_only_in_the_envelope_still_resolves(): void
    {
        // Bcc'd: the reply address is only in Brevo's RCPT TO list.
        $this->deliver(['items' => [$this->item(['To' => [['Name' => null, 'Address' => 'someone@example.test']]])]])
            ->assertOk()
            ->assertJsonPath('statuses.posted', 1);
    }

    public function test_a_retried_delivery_is_a_duplicate_and_still_answers_200(): void
    {
        $this->deliver($this->payload())->assertOk()->assertJsonPath('statuses.posted', 1);
        $this->deliver($this->payload())->assertOk()->assertExactJson(['statuses' => ['duplicate' => 1], 'ignored' => 0, 'failed' => 0]);

        // The same message under another Brevo id (delivered twice) is caught by its Message-ID.
        $this->deliver(['items' => [$this->item(['Uuid' => ['00000000-0000-4000-8000-000000000003']])]])
            ->assertOk()
            ->assertJsonPath('statuses.duplicate', 1);

        $this->assertSame(1, InboundEmail::query()->count());
        $this->assertSame(1, ItemMessage::query()->where('source', MessageSource::Email->value)->count());
    }

    public function test_an_auto_reply_is_recorded_and_dropped(): void
    {
        $item = $this->item();
        $item['Headers']['Auto-Submitted'] = 'auto-replied';
        $item['Subject'] = 'Out of office';

        $this->deliver(['items' => [$item]])->assertOk()->assertJsonPath('statuses.dropped_automated', 1);

        $this->assertSame('auto-submitted', InboundEmail::query()->sole()->status_reason);
        $this->assertSame(0, ItemMessage::query()->where('source', MessageSource::Email->value)->count());
    }

    public function test_a_reply_from_another_address_is_held_and_only_the_bound_recipient_is_asked(): void
    {
        $item = $this->item(['From' => ['Name' => 'Gary Guest', 'Address' => 'gary@lookalike.example.test']]);
        $item['Headers']['From'] = 'Gary Guest <gary@lookalike.example.test>';

        $this->deliver(['items' => [$item]])->assertOk()->assertJsonPath('statuses.held', 1);

        $this->assertSame('from_mismatch', InboundEmail::query()->sole()->status_reason);
        $this->assertSame(0, ItemMessage::query()->where('source', MessageSource::Email->value)->count());
        $held = Mail::queued(HeldReplyMail::class);
        $this->assertCount(1, $held);
        $this->assertSame('gary@example.test', $held->sole()->data->recipientEmail);
    }

    public function test_an_authentication_result_in_the_payload_is_only_believed_for_brevos_configured_authserv_id(): void
    {
        // The mailbox host's id is trusted for IMAP mail. A sender writing that host's
        // dmarc=pass into a message sent through Brevo gains nothing: it is held.
        config(['inbound-mail.trusted_authserv_id' => 'mx.example.test']);
        $forged = $this->item();
        $forged['Headers']['Authentication-Results'] = 'mx.example.test; spf=pass smtp.mailfrom=example.test; dmarc=pass header.from=example.test';
        $this->deliver(['items' => [$forged]])->assertOk()->assertJsonPath('statuses.held', 1);
        $this->assertSame('unauthenticated', InboundEmail::query()->sole()->status_reason);

        // Once Brevo's own verdict has been verified and its id configured, it is believed.
        config(['inbound-mail.brevo.trusted_authserv_id' => 'inbound.brevo.example.test']);
        $verified = $this->item(['Uuid' => ['00000000-0000-4000-8000-000000000004'], 'MessageId' => '<CAGmail0043@mail.example.test>']);
        $verified['Headers']['Authentication-Results'] = [
            'inbound.brevo.example.test; spf=pass smtp.mailfrom=example.test; dkim=pass header.d=example.test; dmarc=pass header.from=example.test',
            'mx.example.test; dmarc=pass header.from=example.test',
        ];
        $this->deliver(['items' => [$verified]])->assertOk()->assertJsonPath('statuses.posted', 1);
    }

    public function test_bodies_are_bounded_at_the_request_the_raw_message_and_the_posted_text(): void
    {
        // Over the request limit: refused before the body is parsed, nothing recorded.
        config(['inbound-mail.brevo.max_request_bytes' => 4096]);
        $this->deliver(['items' => [$this->item(['RawTextBody' => str_repeat('a', 5000)])]])->assertStatus(413);
        $this->assertSame(0, InboundEmail::query()->count());

        // Within the request limit but over the raw-message limit: recorded and dropped.
        config(['inbound-mail.brevo.max_request_bytes' => 1024 * 1024, 'inbound-mail.max_raw_bytes' => 8192]);
        $this->deliver(['items' => [$this->item(['RawTextBody' => str_repeat('a', 9000), 'RawHtmlBody' => null])]])
            ->assertOk()
            ->assertJsonPath('statuses.dropped_too_large', 1);
        $this->assertNull(InboundEmail::query()->sole()->raw_message);

        // A long reply is posted cut to the message limit.
        config(['inbound-mail.max_raw_bytes' => 10 * 1024 * 1024]);
        $long = $this->item(['Uuid' => ['00000000-0000-4000-8000-000000000005'], 'MessageId' => '<long@mail.example.test>', 'RawTextBody' => str_repeat('abcde', 2000), 'RawHtmlBody' => null]);
        $this->deliver(['items' => [$long]])->assertOk()->assertJsonPath('statuses.posted', 1);
        $this->assertSame(5000, mb_strlen(ItemMessage::query()->where('source', MessageSource::Email->value)->sole()->body));

        // At most 50 items per request.
        $this->deliver(['items' => array_fill(0, 51, $this->item())])->assertUnprocessable();
    }

    public function test_a_malformed_payload_is_refused(): void
    {
        $this->deliver([])->assertUnprocessable();
        $this->deliver(['items' => []])->assertUnprocessable();
        $this->deliver(['items' => [$this->item(['From' => 'gary@example.test'])]])->assertUnprocessable();
        $this->deliver(['items' => [$this->item(['Headers' => array_fill_keys(array_map(fn (int $i): string => 'X-H'.$i, range(1, 501)), 'v')])]])->assertUnprocessable();
        $this->assertSame(0, InboundEmail::query()->count());
    }

    public function test_a_failure_before_the_message_is_recorded_asks_brevo_to_retry(): void
    {
        $this->failRecording = true;
        InboundEmail::creating(function (): void {
            if ($this->failRecording) {
                throw new RuntimeException('database unavailable');
            }
        });

        // Brevo retries only a 429 (any 5xx is discarded), so that is the answer.
        $this->deliver($this->payload())
            ->assertStatus(429)
            ->assertHeader('Retry-After', '600')
            ->assertJsonPath('failed', 1);
        $this->assertSame(0, InboundEmail::query()->count());

        $this->failRecording = false;
        $this->deliver($this->payload())->assertOk()->assertJsonPath('statuses.posted', 1);
        $this->assertSame(1, ItemMessage::query()->where('source', MessageSource::Email->value)->count());
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<Response>
     */
    private function deliver(array $payload, string $authorization = 'Bearer '.self::TOKEN): TestResponse
    {
        return $this->postJson(self::URL, $payload, ['Authorization' => $authorization]);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return ['items' => [$this->item()]];
    }

    /**
     * The fixture's one item for this test's reply token, with fields replaced.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(array $overrides = []): array
    {
        $json = str_replace('{{TOKEN}}', $this->replyToken, (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/InboundMail/brevo-webhook.json'));
        /** @var array{items: list<array<string, mixed>>} $payload */
        $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return array_replace($payload['items'][0], $overrides);
    }
}
