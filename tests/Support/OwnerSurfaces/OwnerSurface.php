<?php

namespace Tests\Support\OwnerSurfaces;

use Closure;
use Tests\TestCase;

/**
 * How the owner-blind census treats one owner-reachable surface (a route, a domain action, a
 * projection method, a Mailable, a push payload, an API/MCP operation).
 *
 * - probe: run it as an owner of the seeded list; everything it returns (body, headers, rendered
 *   mail, JSON) is scanned for the sentinels. `mustContain` are owner-visible canaries that prove
 *   the probe really reached the list's data.
 * - refused: an owner must be refused (403/404/422); the refusal itself is scanned too.
 * - exempt: not list-scoped or not reachable by an owner; the reason is for the reviewer.
 */
final class OwnerSurface
{
    public const PROBE = 'probe';

    public const REFUSED = 'refused';

    public const EXEMPT = 'exempt';

    /**
     * @param  (Closure(CensusFixture, TestCase): mixed)|null  $run
     * @param  list<string>  $mustContain
     */
    private function __construct(
        public readonly string $kind,
        public readonly ?Closure $run,
        public readonly string $reason,
        public readonly array $mustContain,
    ) {}

    /**
     * @param  Closure(CensusFixture, TestCase): mixed  $run
     * @param  list<string>  $mustContain
     */
    public static function probe(Closure $run, array $mustContain = []): self
    {
        return new self(self::PROBE, $run, '', $mustContain);
    }

    /** @param  Closure(CensusFixture, TestCase): mixed  $run */
    public static function refused(Closure $run, string $reason): self
    {
        return new self(self::REFUSED, $run, $reason, []);
    }

    public static function exempt(string $reason): self
    {
        return new self(self::EXEMPT, null, $reason, []);
    }
}
