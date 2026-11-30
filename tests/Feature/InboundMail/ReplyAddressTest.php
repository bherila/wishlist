<?php

namespace Tests\Feature\InboundMail;

use App\Models\ReplyToken;
use App\Models\User;
use App\Support\InboundMail\ReplyAddress;
use App\Support\InboundMail\ReplySubject;
use App\Support\Mail\Audience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

final class ReplyAddressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inbound-mail.reply_domain' => 'Reply.Example.Test']);
    }

    public function test_issue_returns_a_26_char_lowercase_base32_address_and_stores_only_its_hash(): void
    {
        $user = User::factory()->create();
        $issued = (new ReplyAddress)->issue(new ReplySubject('item', '01JDEMO'), $user->id, Audience::Guests);

        $this->assertMatchesRegularExpression('/^r-[a-z2-7]{26}@reply\.example\.test$/', $issued->address);
        $row = ReplyToken::query()->findOrFail($issued->tokenId);
        $this->assertSame(hash('sha256', $issued->token), $row->token_hash);
        $this->assertDatabaseMissing('reply_tokens', ['token_hash' => $issued->token]);
        $this->assertSame(Audience::Guests, $row->audience);
        $this->assertNotNull($row->expires_at);
    }

    public function test_resolve_finds_the_lane_case_insensitively_and_ignores_other_domains(): void
    {
        $user = User::factory()->create();
        $addresses = new ReplyAddress;
        $issued = $addresses->issue(new ReplySubject('item', '01JDEMO'), $user->id, Audience::Everyone);

        $this->assertSame($issued->tokenId, $addresses->resolve(['someone@example.test', strtoupper($issued->address)])?->id);
        $this->assertNull($addresses->resolve(['r-'.$issued->token.'@elsewhere.example.test']));
        $this->assertNull($addresses->resolve(['r-'.str_repeat('a', 26).'@reply.example.test']));
        $this->assertNull($addresses->resolve(['r-'.substr($issued->token, 1).'@reply.example.test']));
    }

    public function test_revoked_and_expired_tokens_do_not_resolve(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $addresses = new ReplyAddress;
        $subject = new ReplySubject('item', '01JDEMO');

        $revoked = $addresses->issue($subject, $user->id, Audience::Guests);
        $addresses->revoke(ReplyToken::query()->findOrFail($revoked->tokenId));
        $this->assertNull($addresses->resolve([$revoked->address]));

        $expired = $addresses->issue($subject, $user->id, Audience::Guests, now()->subMinute());
        $this->assertNull($addresses->resolve([$expired->address]));

        // Removing a member rotates every token they hold, and nobody else's.
        $a = $addresses->issue($subject, $user->id, Audience::Guests);
        $b = $addresses->issue(new ReplySubject('item', '01JOTHER'), $user->id, Audience::Everyone);
        $kept = $addresses->issue($subject, $other->id, Audience::Guests);
        // Three live rows: the expired one counts too.
        $this->assertSame(3, $addresses->revokeForRecipient($user->id));
        $this->assertNull($addresses->resolve([$a->address]));
        $this->assertNull($addresses->resolve([$b->address]));
        $this->assertNotNull($addresses->resolve([$kept->address]));

        $this->assertSame(1, $addresses->revokeForSubject($subject));
        $this->assertNull($addresses->resolve([$kept->address]));
    }

    public function test_issuing_without_a_reply_domain_fails_loudly(): void
    {
        config(['inbound-mail.reply_domain' => null]);
        $this->expectException(LogicException::class);

        (new ReplyAddress)->issue(new ReplySubject('item', '01JDEMO'), User::factory()->create()->id, Audience::Guests);
    }
}
