<?php

namespace Tests\Feature\InboundMail;

use App\Models\InboundEmail;
use App\Models\ReplyToken;
use App\Models\User;
use App\Support\InboundMail\AcceptedReply;
use App\Support\InboundMail\Contracts\HeldReplyNotifier;
use App\Support\InboundMail\Contracts\InboundMailSource;
use App\Support\InboundMail\Contracts\ReplyHandler;
use App\Support\InboundMail\Contracts\ReplyParticipants;
use App\Support\InboundMail\InboundMessage;
use App\Support\InboundMail\InboundPipeline;
use App\Support\InboundMail\InboundStatus;
use App\Support\InboundMail\IssuedReplyAddress;
use App\Support\InboundMail\ReplyAddress;
use App\Support\InboundMail\ReplySubject;
use App\Support\Mail\Audience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use RuntimeException;
use Tests\TestCase;

final class InboundPipelineTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<AcceptedReply> */
    private array $posted = [];

    /** @var list<array{int, string}> */
    private array $held = [];

    /** @var array<int, true> */
    private array $ownerIds = [];

    private bool $handlerRefuses = false;

    private User $pat;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inbound-mail.reply_domain' => 'reply.example.test', 'inbound-mail.trusted_authserv_id' => null]);

        $this->pat = User::factory()->create(['email' => 'pat@example.test']);

        $this->app->instance(ReplyHandler::class, new class($this) implements ReplyHandler
        {
            public function __construct(private readonly InboundPipelineTest $test) {}

            public function handle(AcceptedReply $reply): void
            {
                $this->test->record($reply);
            }
        });
        $this->app->instance(HeldReplyNotifier::class, new class($this) implements HeldReplyNotifier
        {
            public function __construct(private readonly InboundPipelineTest $test) {}

            public function notify(InboundEmail $held, ReplyToken $token, string $boundAddress): void
            {
                $this->test->recordHold($held->id, $boundAddress);
            }
        });
        $this->app->instance(ReplyParticipants::class, new class($this) implements ReplyParticipants
        {
            public function __construct(private readonly InboundPipelineTest $test) {}

            public function emailFor(int $userId): ?string
            {
                $email = User::query()->whereKey($userId)->value('email');

                return is_string($email) ? $email : null;
            }

            public function isOwnerSide(ReplySubject $subject, int $userId): bool
            {
                return $this->test->isOwner($userId);
            }
        });
    }

    public function record(AcceptedReply $reply): void
    {
        if ($this->handlerRefuses) {
            throw new RuntimeException('no longer a member');
        }
        $this->posted[] = $reply;
    }

    public function recordHold(int $id, string $bound): void
    {
        $this->held[] = [$id, $bound];
    }

    public function isOwner(int $userId): bool
    {
        return isset($this->ownerIds[$userId]);
    }

    public function test_a_gmail_reply_lands_in_the_audience_of_the_email_it_answers(): void
    {
        $issued = $this->issue(Audience::Guests);

        $status = $this->pipeline()->process($this->fixture('gmail-reply.eml', $issued));

        $this->assertSame(InboundStatus::Posted, $status);
        $this->assertCount(1, $this->posted);
        $reply = $this->posted[0];
        $this->assertSame(Audience::Guests, $reply->audience);
        $this->assertSame($this->pat->id, $reply->authorUserId);
        $this->assertSame('item:01JITEM', $reply->subject->key());
        $this->assertSame("I'm in for \$40 too. Sage it is!", $reply->body);
        $this->assertSame('CAGmail0001+abc@mail.example.test', $reply->messageId);
        $this->assertNotNull(ReplyToken::query()->findOrFail($issued->tokenId)->last_used_at);
    }

    public function test_an_everyone_email_reply_stays_in_everyone(): void
    {
        $issued = $this->issue(Audience::Everyone);

        $this->assertSame(InboundStatus::Posted, $this->pipeline()->process($this->fixture('apple-mail-reply.eml', $issued)));
        $this->assertSame(Audience::Everyone, $this->posted[0]->audience);
    }

    public function test_an_owner_reply_always_lands_in_everyone(): void
    {
        $this->ownerIds[$this->pat->id] = true;
        // Even a token minted for the guests lane (which owners should never hold).
        $issued = $this->issue(Audience::Guests);

        $this->assertSame(InboundStatus::Posted, $this->pipeline()->process($this->fixture('outlook-reply.eml', $issued)));
        $this->assertSame(Audience::Everyone, $this->posted[0]->audience);
    }

    public function test_the_same_message_is_posted_once_by_source_id_and_by_message_id(): void
    {
        $issued = $this->issue(Audience::Guests);
        $pipeline = $this->pipeline();

        $this->assertSame(InboundStatus::Posted, $pipeline->process($this->fixture('gmail-reply.eml', $issued, 'INBOX:1')));
        // Same source id again (the mailbox handed it over twice).
        $this->assertSame(InboundStatus::Duplicate, $pipeline->process($this->fixture('gmail-reply.eml', $issued, 'INBOX:1')));
        // Same Message-ID under a new source id (moved back, or a second source).
        $this->assertSame(InboundStatus::Duplicate, $pipeline->process($this->fixture('gmail-reply.eml', $issued, 'INBOX:99')));

        $this->assertCount(1, $this->posted);
        $this->assertSame(1, InboundEmail::query()->count());
        $this->assertNotNull(InboundEmail::query()->value('raw_message'));
    }

    public function test_auto_replies_and_bounces_are_dropped(): void
    {
        $issued = $this->issue(Audience::Guests);

        $this->assertSame(InboundStatus::DroppedAutomated, $this->pipeline()->process($this->fixture('auto-reply.eml', $issued)));
        $this->assertSame(InboundStatus::DroppedAutomated, $this->pipeline()->process($this->fixture('bounce.eml', $issued)));
        $this->assertSame([], $this->posted);
    }

    public function test_a_forged_from_is_held_and_the_bound_address_is_told(): void
    {
        $issued = $this->issue(Audience::Guests);

        $this->assertSame(InboundStatus::Held, $this->pipeline()->process($this->fixture('forged-from.eml', $issued)));

        $this->assertSame([], $this->posted);
        $row = InboundEmail::query()->sole();
        $this->assertSame('from_mismatch', $row->status_reason);
        $this->assertSame([[$row->id, 'pat@example.test']], $this->held);

        // Confirming from the bound address releases it into the token's lane.
        $this->assertSame(InboundStatus::Posted, $this->pipeline()->releaseHeld($row->refresh()));
        $released = $this->postedReply(0);
        $this->assertSame(Audience::Guests, $released->audience);
        $this->assertSame($this->pat->id, $released->authorUserId);
        // And only once.
        $this->assertSame(InboundStatus::Posted, $this->pipeline()->releaseHeld($row->refresh()));
        $this->assertCount(1, $this->posted);
    }

    public function test_a_row_left_processing_by_a_dead_worker_is_resumed_not_dropped(): void
    {
        $issued = $this->issue(Audience::Guests);
        $message = $this->fixture('gmail-reply.eml', $issued, 'INBOX:7');
        $this->interruptedRow($message, minutesAgo: 10);

        $this->assertSame(InboundStatus::Posted, $this->pipeline()->process($message));

        $this->assertCount(1, $this->posted);
        $this->assertSame(InboundStatus::Posted, InboundEmail::query()->sole()->status);
        // Finished now: the next delivery of the same message is a plain duplicate.
        $this->assertSame(InboundStatus::Duplicate, $this->pipeline()->process($message));
        $this->assertCount(1, $this->posted);
    }

    public function test_a_row_another_worker_is_still_processing_is_left_alone(): void
    {
        $issued = $this->issue(Audience::Guests);
        $message = $this->fixture('gmail-reply.eml', $issued, 'INBOX:8');
        $this->interruptedRow($message, minutesAgo: 1);

        $this->assertSame(InboundStatus::Duplicate, $this->pipeline()->process($message));
        $this->assertSame([], $this->posted);
        $this->assertSame(InboundStatus::Processing, InboundEmail::query()->sole()->status);
    }

    public function test_two_confirmations_of_one_held_reply_post_it_once(): void
    {
        $issued = $this->issue(Audience::Guests);
        $this->pipeline()->process($this->fixture('forged-from.eml', $issued));
        // Two requests, each holding its own copy of the row read while it was still held.
        $first = InboundEmail::query()->sole();
        $second = InboundEmail::query()->sole();

        $this->assertSame(InboundStatus::Posted, $this->pipeline()->releaseHeld($first));
        $this->assertSame(InboundStatus::Posted, $this->pipeline()->releaseHeld($second));

        $this->assertCount(1, $this->posted);
    }

    public function test_a_release_whose_worker_died_can_be_confirmed_again_once_stale(): void
    {
        $issued = $this->issue(Audience::Guests);
        $this->pipeline()->process($this->fixture('forged-from.eml', $issued));
        $row = InboundEmail::query()->sole();
        // Claimed for release (held → processing), then the worker died.
        InboundEmail::query()->whereKey($row->id)->update(['status' => InboundStatus::Processing->value, 'updated_at' => now()]);

        $this->assertSame(InboundStatus::Processing, $this->pipeline()->releaseHeld($row));
        $this->assertSame([], $this->posted);

        $this->travel(InboundPipeline::STALE_PROCESSING_SECONDS + 1)->seconds();
        $this->assertSame(InboundStatus::Posted, $this->pipeline()->releaseHeld($row));
        $this->assertCount(1, $this->posted);
    }

    public function test_a_held_reply_whose_token_was_revoked_is_not_released(): void
    {
        $issued = $this->issue(Audience::Guests);
        $this->pipeline()->process($this->fixture('forged-from.eml', $issued));
        app(ReplyAddress::class)->revokeForRecipient($this->pat->id);

        $this->assertSame(InboundStatus::DroppedInvalidToken, $this->pipeline()->releaseHeld(InboundEmail::query()->sole()));
        $this->assertSame([], $this->posted);
    }

    public function test_when_a_trusted_authserv_id_is_set_dmarc_must_pass(): void
    {
        config(['inbound-mail.trusted_authserv_id' => 'mx.reply.example.test']);
        $issued = $this->issue(Audience::Guests);

        // Gmail fixture carries the host's dmarc=pass.
        $this->assertSame(InboundStatus::Posted, $this->pipeline()->process($this->fixture('gmail-reply.eml', $issued)));
        // Apple fixture has a matching From but no Authentication-Results from the host.
        $this->assertSame(InboundStatus::Held, $this->pipeline()->process($this->fixture('apple-mail-reply.eml', $issued)));
        $this->assertSame('unauthenticated', InboundEmail::query()->where('status', InboundStatus::Held)->value('status_reason'));
    }

    public function test_the_mailbox_hosts_authserv_id_is_never_trusted_in_mail_another_source_delivered(): void
    {
        config(['inbound-mail.trusted_authserv_id' => 'mx.reply.example.test', 'inbound-mail.brevo.trusted_authserv_id' => null]);
        $issued = $this->issue(Audience::Guests);

        // The Gmail fixture's Authentication-Results names the mailbox host. Arriving by IMAP it
        // is that host's verdict; arriving through Brevo it is a header the sender could write.
        $this->assertSame(InboundStatus::Held, $this->pipeline()->process($this->fixture('gmail-reply.eml', $issued, 'brevo-1', 'brevo')));
        $this->assertSame('unauthenticated', InboundEmail::query()->sole()->status_reason);
        $this->assertSame([], $this->posted);
    }

    public function test_a_source_with_its_own_authserv_id_is_judged_by_that_id_alone(): void
    {
        config(['inbound-mail.trusted_authserv_id' => null, 'inbound-mail.brevo.trusted_authserv_id' => 'inbound.brevo.example.test']);
        $issued = $this->issue(Audience::Guests);
        $brevoVerdict = "Authentication-Results: inbound.brevo.example.test; spf=pass smtp.mailfrom=example.test; dmarc=pass header.from=example.test\r\n";

        // Brevo's own verdict on top: posted.
        $message = $this->fixture('apple-mail-reply.eml', $issued, 'brevo-1', 'brevo');
        $this->assertSame(InboundStatus::Posted, $this->pipeline()->process(new InboundMessage('brevo', 'brevo-1', $brevoVerdict.$message->raw)));
        // The mailbox host's verdict means nothing for Brevo mail, and only the topmost header
        // with Brevo's id counts, so a forged pass below a real fail does not help.
        $forgedBelow = "Authentication-Results: inbound.brevo.example.test; dmarc=fail header.from=example.test\r\n".$brevoVerdict;
        $this->assertSame(InboundStatus::Held, $this->pipeline()->process($this->fixture('gmail-reply.eml', $issued, 'brevo-2', 'brevo')));
        $this->assertSame(InboundStatus::Held, $this->pipeline()->process(new InboundMessage('brevo', 'brevo-3', $forgedBelow.str_replace('CAGmail0001', 'CAGmail0003', $this->fixture('gmail-reply.eml', $issued)->raw))));
        // Authentication is now required everywhere, and IMAP mail has no trusted id of its own.
        $this->assertSame(InboundStatus::Held, $this->pipeline()->process(new InboundMessage('imap', 'INBOX:4', str_replace('CAGmail0001', 'CAGmail0004', $this->fixture('gmail-reply.eml', $issued)->raw))));
        $this->assertCount(1, $this->posted);
    }

    public function test_unknown_revoked_and_missing_tokens_are_dropped(): void
    {
        $issued = $this->issue(Audience::Guests);
        app(ReplyAddress::class)->revoke(ReplyToken::query()->findOrFail($issued->tokenId));

        $this->assertSame(InboundStatus::DroppedInvalidToken, $this->pipeline()->process($this->fixture('gmail-reply.eml', $issued)));

        $raw = "From: pat@example.test\r\nTo: hello@example.test\r\nMessage-ID: <x1@example.test>\r\nSubject: hi\r\n\r\nhello\r\n";
        $this->assertSame(InboundStatus::DroppedNoToken, $this->pipeline()->process(new InboundMessage('test', 'no-token', $raw)));
        $this->assertSame([], $this->posted);
    }

    public function test_a_handler_refusal_is_recorded_and_not_retried(): void
    {
        $this->handlerRefuses = true;
        $issued = $this->issue(Audience::Guests);

        $this->assertSame(InboundStatus::Failed, $this->pipeline()->process($this->fixture('gmail-reply.eml', $issued)));
        $this->assertSame(RuntimeException::class, InboundEmail::query()->value('status_reason'));
        $this->assertSame(InboundStatus::Duplicate, $this->pipeline()->process($this->fixture('gmail-reply.eml', $issued)));
    }

    public function test_an_oversized_message_is_recorded_without_its_raw_copy_and_dropped(): void
    {
        config(['inbound-mail.max_raw_bytes' => 100]);
        $issued = $this->issue(Audience::Guests);

        $this->assertSame(InboundStatus::DroppedTooLarge, $this->pipeline()->process($this->fixture('gmail-reply.eml', $issued)));
        $this->assertNull(InboundEmail::query()->sole()->raw_message);
        $this->assertSame([], $this->posted);
    }

    public function test_a_message_with_bytes_that_are_not_utf8_is_recorded_and_still_released(): void
    {
        $issued = $this->issue(Audience::Guests);
        $raw = "From: someone@forged.example.test\r\nTo: r-{$issued->token}@reply.example.test\r\nMessage-ID: <latin1@example.test>\r\n"
            ."Content-Type: text/plain; charset=iso-8859-1\r\nContent-Transfer-Encoding: 8bit\r\nSubject: hi\r\n\r\nCaf\xE9 au lait\r\n";

        $this->assertSame(InboundStatus::Held, $this->pipeline()->process(new InboundMessage('test', 'latin1', $raw)));
        $row = InboundEmail::query()->sole();
        $this->assertSame($raw, $row->rawMessage());

        $this->assertSame(InboundStatus::Posted, $this->pipeline()->releaseHeld($row));
        $this->assertSame('Café au lait', $this->postedReply(0)->body);
    }

    public function test_the_poll_command_processes_and_marks_each_message(): void
    {
        $issued = $this->issue(Audience::Guests);
        $source = new class([$this->fixture('gmail-reply.eml', $issued, 'a'), $this->fixture('auto-reply.eml', $issued, 'b')]) implements InboundMailSource
        {
            /** @var list<string> */
            public array $marked = [];

            public bool $closed = false;

            /** @param list<InboundMessage> $messages */
            public function __construct(private readonly array $messages) {}

            public function name(): string
            {
                return 'test';
            }

            public function fetch(int $limit): iterable
            {
                return array_slice($this->messages, 0, $limit);
            }

            public function markProcessed(InboundMessage $message): void
            {
                $this->marked[] = $message->sourceId;
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };
        $this->app->instance(InboundMailSource::class, $source);

        $this->command('inbound-mail:poll')->expectsOutput('dropped_automated: 1, posted: 1')->assertSuccessful();

        $this->assertSame(['a', 'b'], $source->marked);
        $this->assertTrue($source->closed);
        $this->assertCount(1, $this->posted);
    }

    public function test_a_reply_to_an_address_issued_on_the_previous_reply_domain_still_posts_through_imap(): void
    {
        config(['inbound-mail.reply_domain' => 'example.test']);
        $issued = $this->issue(Audience::Guests);
        $this->assertStringEndsWith('@example.test', $issued->address);
        $raw = str_replace('r-{{TOKEN}}@reply.example.test', $issued->address, (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/InboundMail/gmail-reply.eml'));

        // The reply domain moves to a subdomain served by a webhook; the old mailbox drains.
        config(['inbound-mail.reply_domain' => 'reply.example.test', 'inbound-mail.legacy_reply_domains' => []]);
        $this->assertSame(InboundStatus::DroppedNoToken, $this->pipeline()->process(new InboundMessage('imap', 'INBOX:1', $raw)));

        config(['inbound-mail.legacy_reply_domains' => ['example.test']]);
        $this->assertSame(InboundStatus::Posted, $this->pipeline()->process(new InboundMessage('imap', 'INBOX:2', str_replace('CAGmail0001', 'CAGmail0002', $raw))));
        $this->assertSame(Audience::Guests, $this->postedReply(0)->audience);
    }

    public function test_prune_drops_raw_messages_and_expires_held_ones(): void
    {
        $issued = $this->issue(Audience::Guests);
        $this->pipeline()->process($this->fixture('forged-from.eml', $issued));
        $this->pipeline()->process($this->fixture('gmail-reply.eml', $issued));

        $this->travel(31)->days();
        $this->command('inbound-mail:prune')->assertSuccessful();

        $this->assertSame(0, InboundEmail::query()->whereNotNull('raw_message')->count());
        $this->assertSame(InboundStatus::HeldExpired, InboundEmail::query()->where('message_id', 'forged-0001@forged.example.test')->sole()->status);

        $this->travel(400)->days();
        $this->command('inbound-mail:prune')->assertSuccessful();
        $this->assertSame(0, InboundEmail::query()->count());
        $this->assertSame(0, ReplyToken::query()->count());
    }

    /** The row a poll records before handing the message on, left behind by a worker that died. */
    private function interruptedRow(InboundMessage $message, int $minutesAgo): InboundEmail
    {
        $messageId = $message->messageId();
        $row = InboundEmail::query()->create([
            'source' => $message->source,
            'source_id' => $message->sourceId,
            'message_id_hash' => $messageId === null ? null : hash('sha256', strtolower($messageId)),
            'message_id' => $messageId,
            'from_address' => $message->fromAddress(),
            'status' => InboundStatus::Processing,
            'raw_message' => InboundEmail::encodeRaw($message->raw),
            'received_at' => now(),
        ]);
        InboundEmail::query()->whereKey($row->id)->update(['created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now()->subMinutes($minutesAgo)]);

        return $row;
    }

    private function postedReply(int $index): AcceptedReply
    {
        $this->assertArrayHasKey($index, $this->posted);

        return $this->posted[$index];
    }

    private function command(string $name): PendingCommand
    {
        $command = $this->artisan($name);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function pipeline(): InboundPipeline
    {
        return $this->app->make(InboundPipeline::class);
    }

    private function issue(Audience $audience): IssuedReplyAddress
    {
        return app(ReplyAddress::class)->issue(new ReplySubject('item', '01JITEM'), $this->pat->id, $audience);
    }

    private function fixture(string $name, IssuedReplyAddress $issued, ?string $sourceId = null, string $source = 'test'): InboundMessage
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/InboundMail/'.$name);

        return new InboundMessage($source, $sourceId ?? $name, str_replace('{{TOKEN}}', $issued->token, $raw));
    }
}
