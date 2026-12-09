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

    public function test_an_address_issued_before_the_reply_domain_moved_resolves_while_its_domain_is_listed_as_legacy(): void
    {
        $user = User::factory()->create();
        $addresses = new ReplyAddress;
        config(['inbound-mail.reply_domain' => 'example.test']);
        $old = $addresses->issue(new ReplySubject('item', '01JDEMO'), $user->id, Audience::Guests);
        $this->assertStringEndsWith('@example.test', $old->address);

        // The reply domain moves to a subdomain: new addresses are issued there...
        config(['inbound-mail.reply_domain' => 'reply.example.test', 'inbound-mail.legacy_reply_domains' => []]);
        $new = $addresses->issue(new ReplySubject('item', '01JDEMO'), $user->id, Audience::Guests);
        $this->assertStringEndsWith('@reply.example.test', $new->address);
        $this->assertSame($new->tokenId, $addresses->resolve([$new->address])?->id);
        // ...and an address on the old domain no longer resolves until that domain is listed.
        $this->assertNull($addresses->resolve([$old->address]));
        $this->assertFalse($addresses->addressedToUs([$old->address]));

        config(['inbound-mail.legacy_reply_domains' => [' Example.Test ']]);
        $this->assertSame(['reply.example.test', 'example.test'], ReplyAddress::acceptedDomains());
        // A fresh instance: nothing is cached, and the assertions above do not narrow these.
        $listed = new ReplyAddress;
        $this->assertSame($old->tokenId, $listed->resolve([$old->address])?->id);
        $this->assertTrue($listed->addressedToUs([$old->address]));
        // A token is a token on any accepted domain; a stranger's domain still resolves nothing.
        $this->assertSame($old->tokenId, $addresses->resolve(['r-'.$old->token.'@reply.example.test'])?->id);
        $this->assertNull($addresses->resolve(['r-'.$old->token.'@elsewhere.example.test']));
        // Issuance never uses a legacy domain.
        $this->assertStringEndsWith('@reply.example.test', $addresses->issue(new ReplySubject('item', '01JDEMO'), $user->id, Audience::Guests)->address);

        // Without a current reply domain nothing resolves, legacy or not.
        config(['inbound-mail.reply_domain' => null]);
        $this->assertSame([], ReplyAddress::acceptedDomains());
        $this->assertNull($addresses->resolve([$old->address]));
    }

    public function test_the_legacy_domain_list_is_read_from_a_comma_separated_variable(): void
    {
        putenv('MAIL_REPLY_LEGACY_DOMAINS= example.test, ,old.example.test ');
        try {
            $config = require base_path('config/inbound-mail.php');
        } finally {
            putenv('MAIL_REPLY_LEGACY_DOMAINS');
        }

        $this->assertSame(['example.test', 'old.example.test'], $config['legacy_reply_domains']);
        $this->assertSame([], (require base_path('config/inbound-mail.php'))['legacy_reply_domains']);
    }

    public function test_issuing_without_a_reply_domain_fails_loudly(): void
    {
        config(['inbound-mail.reply_domain' => null]);
        $this->expectException(LogicException::class);

        (new ReplyAddress)->issue(new ReplySubject('item', '01JDEMO'), User::factory()->create()->id, Audience::Guests);
    }
}
