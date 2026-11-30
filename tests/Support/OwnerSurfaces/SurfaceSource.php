<?php

namespace Tests\Support\OwnerSurfaces;

/**
 * Discovers the owner-reachable surfaces of one kind that exist in the application right now,
 * as stable keys ("route:lists.show", "action:ClaimItem", "mail:App\Mail\Invitation"). The
 * census fails for any discovered key that no SurfaceRegistrations entry classifies.
 *
 * Add a class implementing this under tests/Support/OwnerSurfaces/Sources/ for a new kind of
 * surface (the API/MCP stream adds one for the operation registry). Discovery must come from
 * the application itself (router, filesystem, registry), never from a hand-written list.
 */
interface SurfaceSource
{
    /** @return list<string> */
    public function discover(): array;
}
