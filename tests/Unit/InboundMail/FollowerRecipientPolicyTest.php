<?php

namespace Tests\Unit\InboundMail;

use App\Mail\Recipients\Follower;
use App\Mail\Recipients\FollowerDirectory;
use App\Mail\Recipients\FollowerRecipientPolicy;
use App\Support\InboundMail\ReplySubject;
use App\Support\Mail\Audience;
use PHPUnit\Framework\TestCase;

final class FollowerRecipientPolicyTest extends TestCase
{
    public function test_owners_never_get_guests_mail_and_the_author_and_muted_are_skipped(): void
    {
        $policy = new FollowerRecipientPolicy(new class implements FollowerDirectory
        {
            public function followersOf(ReplySubject $subject): iterable
            {
                return [
                    new Follower(1, 'owner@example.test', 'Owner', ownerSide: true),
                    new Follower(2, 'coowner@example.test', 'Co-owner', ownerSide: true),
                    new Follower(3, 'author@example.test', 'Author', ownerSide: false),
                    new Follower(4, 'guest@example.test', 'Guest', ownerSide: false),
                    new Follower(5, 'muted@example.test', 'Muted', ownerSide: false, muted: true),
                    new Follower(6, 'removed@example.test', 'Removed', ownerSide: false, activeMember: false),
                    new Follower(7, 'optout@example.test', 'Opted out', ownerSide: false, wantsEmail: false),
                    new Follower(4, 'GUEST@example.test', 'Guest again', ownerSide: false),
                ];
            }
        });
        $subject = new ReplySubject('item', '01JITEM');

        $ids = fn (Audience $audience, ?int $author): array => array_map(fn (Follower $f): int => $f->userId, $policy->recipientsFor($subject, $audience, $author));

        $this->assertSame([4], $ids(Audience::Guests, 3));
        $this->assertSame([1, 2, 4], $ids(Audience::Everyone, 3));
        // An owner's own message is never mailed back to them; the co-owner gets it.
        $this->assertSame([2, 3, 4], $ids(Audience::Everyone, 1));
        // A system notice (no author) in the guests lane still skips owners.
        $this->assertSame([3, 4], $ids(Audience::Guests, null));
    }
}
