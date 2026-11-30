<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\InvitationLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\TestCase;

/** members.invite reports each address it did not invite with a code the UI can show. */
final class InviteResultCodesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<string>  $emails
     * @return TestResponse<Response>
     */
    private function invite(CensusFixture $f, array $emails): TestResponse
    {
        return $this->actingAs($f->owner)->withCredentials()
            ->withUnencryptedCookie((string) config('session.cookie'), 'census')
            ->json('POST', '/api/v1/lists/'.$f->list->id.'/members', ['emails' => $emails]);
    }

    #[Test]
    public function each_failed_address_carries_a_code(): void
    {
        Event::fake([InvitationRequested::class]);
        $f = CensusFixture::seed();

        $response = $this->invite($f, ['fresh@example.test', $f->guest->email, 'not-an-email']);

        $response->assertCreated();
        $this->assertSame(['fresh@example.test'], array_column($response->json('data.members'), 'email'));
        $this->assertSame(
            ['gwen@example.test' => 'already_member', 'not-an-email' => 'invalid'],
            array_column($response->json('data.failed'), 'code', 'email'),
        );
    }

    #[Test]
    public function the_rate_limit_lists_the_addresses_it_did_not_try(): void
    {
        Event::fake([InvitationRequested::class]);
        $f = CensusFixture::seed();
        // One invitation left in today's per-inviter budget.
        $key = 'invitations:inviter:'.$f->owner->id;
        for ($i = 0; $i < InvitationLimits::PER_INVITER_PER_DAY - 1; $i++) {
            RateLimiter::hit($key, 86400);
        }

        $response = $this->invite($f, ['one@example.test', 'two@example.test', 'three@example.test']);

        $response->assertCreated();
        $this->assertSame(['one@example.test'], array_column($response->json('data.members'), 'email'));
        $this->assertSame(
            ['two@example.test' => 'rate_limited', 'three@example.test' => 'rate_limited'],
            array_column($response->json('data.failed'), 'code', 'email'),
        );
    }
}
