<?php

namespace Tests\Feature\Privacy;

use App\Domain\Lists\Actions\ClaimItem;
use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\Actions\ReleaseClaim;
use App\Domain\Lists\Actions\ShowList;
use App\Domain\Lists\Actions\UpdateItem;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageRecipients;
use App\Domain\Lists\Projections\Projections;
use App\Models\Item;
use App\Models\ItemMessage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\OwnerSurfaces\CensusFixture;
use Tests\Support\OwnerSurfaces\OwnerSurface;
use Tests\Support\OwnerSurfaces\OwnerSurfaceRegistry;
use Tests\TestCase;
use Throwable;

/**
 * The owner-blind census: a list's owners never learn what was claimed.
 *
 * It seeds sentinel claims and a sentinel guests-lane message (CensusFixture), then runs every
 * registered owner-reachable surface as an owner and scans everything it returns. Surfaces are
 * discovered from the application (tests/Support/OwnerSurfaces/Sources: routes, domain actions,
 * projection methods, Mailables, Notifications), so a new one fails this test until it is
 * classified in tests/Support/OwnerSurfaces/Registrations (probe, refused, or exempt with a
 * reason). Streams that add routes, API/MCP operations, Mailables or push payloads add their
 * own Registrations file, and a Source for any new kind of surface.
 */
final class OwnerBlindCensusTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_owner_reachable_surface_is_classified(): void
    {
        $discovered = OwnerSurfaceRegistry::discovered();
        $registered = array_keys(OwnerSurfaceRegistry::registered());

        $unclassified = array_values(array_diff($discovered, $registered));
        $stale = array_values(array_diff($registered, $discovered));

        $this->assertSame([], $unclassified, "Unclassified owner-reachable surfaces. Register each in tests/Support/OwnerSurfaces/Registrations as a probe (preferred), refused, or exempt with a reason:\n".implode("\n", $unclassified));
        $this->assertSame([], $stale, "Registered surfaces that no longer exist; remove them:\n".implode("\n", $stale));
        $this->assertNotEmpty($discovered);
    }

    public function test_no_owner_surface_reveals_a_claim_or_a_guests_message(): void
    {
        Mail::fake();
        $fixture = CensusFixture::seed();
        $failures = [];
        $probed = 0;

        foreach (OwnerSurfaceRegistry::registered() as $key => $surface) {
            if ($surface->kind === OwnerSurface::EXEMPT) {
                $this->assertNotSame('', trim($surface->reason), "{$key} is exempt without a reason.");

                continue;
            }

            DB::beginTransaction();
            try {
                $output = $this->capture($key, $surface, $fixture);
            } finally {
                DB::rollBack();
                $fixture->fresh();
            }

            if ($output instanceof Throwable) {
                $failures[] = "{$key}: ".$output::class.': '.$output->getMessage();

                continue;
            }
            $probed++;

            foreach (CensusFixture::FORBIDDEN_PATTERNS as $pattern) {
                if (preg_match($pattern, $output, $match) === 1) {
                    $failures[] = "{$key}: owner output matches {$pattern} (\"{$match[0]}\")";
                }
            }
            foreach ($surface->mustContain as $canary) {
                if (! str_contains($output, $canary)) {
                    $failures[] = "{$key}: owner output lacks the canary \"{$canary}\", so the probe did not reach the list";
                }
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
        $this->assertGreaterThan(10, $probed);
    }

    public function test_guest_activity_changes_nothing_an_owner_can_see(): void
    {
        $f = CensusFixture::seed();
        $this->travel(5)->minutes();
        $before = $this->ownerSnapshot($f);

        app(ClaimItem::class)->handle($f->guest, $f->plainItem->fresh() ?? $f->plainItem);
        app(ClaimItem::class)->handle($f->guest, $f->partialItem, 5);
        app(ReleaseClaim::class)->handle($f->otherGuest, $f->partialItem);
        app(PostMessage::class)->handle($f->otherGuest, $f->plainItem, ['body' => 'Who is getting this?']);
        // Guests sort out the item the owner over-claimed by lowering its quantity.
        app(ClaimItem::class)->handle($f->guest, $f->overClaimedItem, 1);
        app(ReleaseClaim::class)->handle($f->otherGuest, $f->overClaimedItem);
        $this->travel(5)->minutes();

        $this->assertSame($before, $this->ownerSnapshot($f->fresh()));
    }

    public function test_owners_never_receive_a_guests_message(): void
    {
        $f = CensusFixture::seed();
        // Owners follow the item (they posted on it) and are still not recipients.
        $recipients = MessageRecipients::for($f->guestsMessage)->pluck('id')->all();

        $this->assertNotContains($f->owner->id, $recipients);
        $this->assertNotContains($f->coOwner->id, $recipients);
        $this->assertContains($f->otherGuest->id, $recipients);

        $notice = ItemMessage::query()->whereNull('author_id')->where('item_id', $f->claimedItem->id)->sole();
        $this->assertSame(MessageAudience::Guests, $notice->audience);
        $this->assertSame([$f->guest->id, $f->otherGuest->id], MessageRecipients::for($notice)->pluck('id')->all());

        $overClaimed = ItemMessage::query()->whereNull('author_id')->where('item_id', $f->overClaimedItem->id)->sole();
        $this->assertSame(MessageAudience::Guests, $overClaimed->audience);
        $this->assertStringContainsString('It now asks for 1, and 3 are claimed.', $overClaimed->body);
        $this->assertEqualsCanonicalizing([$f->guest->id, $f->otherGuest->id], MessageRecipients::for($overClaimed)->pluck('id')->all());
    }

    public function test_lowering_a_quantity_below_its_claims_looks_to_the_owner_like_any_edit(): void
    {
        $f = CensusFixture::seed();
        $twin = ['list_id' => $f->list->id, 'name' => 'Twin', 'url' => null, 'price_estimate_cents' => 1200, 'notes' => null, 'quantity' => 4, 'position' => 9];
        $claimed = Item::factory()->create($twin);
        $unclaimed = Item::factory()->create($twin);
        app(ClaimItem::class)->handle($f->guest, $claimed, 3);
        app(ClaimItem::class)->handle($f->otherGuest, $claimed, 1);

        $edits = [];
        foreach ([$claimed, $unclaimed] as $item) {
            $edits[] = $this->withoutIdentity(app(UpdateItem::class)->handle($f->owner, $item, ['quantity' => 1]));
        }
        $views = array_map(
            fn (Item $item): array => $this->withoutIdentity(Projections::for($f->ownerViewer())->item($item->fresh() ?? $item)),
            [$claimed, $unclaimed],
        );

        $this->assertSame($edits[1], $edits[0]);
        $this->assertSame($views[1], $views[0]);
        $this->assertSame(1, $views[0]['quantity']);
        $this->assertSame(0, $views[0]['question_count']);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function withoutIdentity(array $item): array
    {
        unset($item['id'], $item['created_at'], $item['updated_at']);

        return $item;
    }

    private function capture(string $key, OwnerSurface $surface, CensusFixture $fixture): string|Throwable
    {
        assert($surface->run !== null);

        try {
            $result = ($surface->run)($fixture, $this);
        } catch (AuthorizationException|ModelNotFoundException|ValidationException|HttpExceptionInterface $refusal) {
            if ($surface->kind !== OwnerSurface::REFUSED) {
                return $refusal;
            }

            return $refusal->getMessage().json_encode($refusal instanceof ValidationException ? $refusal->errors() : []);
        } catch (\LogicException $refusal) {
            if ($surface->kind !== OwnerSurface::REFUSED) {
                return $refusal;
            }

            return $refusal->getMessage();
        }

        if ($surface->kind === OwnerSurface::REFUSED) {
            return new \RuntimeException("{$key} must refuse an owner but returned a result.");
        }

        return $this->serialize($result);
    }

    private function serialize(mixed $result): string
    {
        if ($result instanceof TestResponse) {
            $this->assertLessThan(500, $result->getStatusCode(), (string) $result->getContent());

            return (string) $result->getContent()."\n".json_encode($result->headers->all());
        }
        if ($result instanceof Mailable) {
            return $result->render()."\n".json_encode([$result->subject, $result->buildViewData()]);
        }

        return (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    private function ownerSnapshot(CensusFixture $f): array
    {
        $projection = Projections::for($f->ownerViewer());

        return [
            'show' => app(ShowList::class)->handle($f->owner, $f->list),
            'card' => $projection->card(),
            'members' => $projection->members(),
            'messages' => $projection->messages($f->plainItem),
            'co_owner' => app(ShowList::class)->handle($f->coOwner, $f->list),
        ];
    }
}
