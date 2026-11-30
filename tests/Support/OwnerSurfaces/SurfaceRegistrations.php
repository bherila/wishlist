<?php

namespace Tests\Support\OwnerSurfaces;

/**
 * Classifies discovered surfaces. Each stream adds its own class under
 * tests/Support/OwnerSurfaces/Registrations/ (one file per stream, so parallel branches do not
 * conflict). A key registered here that no source discovers fails the census, so entries
 * cannot rot.
 */
interface SurfaceRegistrations
{
    /** @return array<string, OwnerSurface> */
    public function surfaces(): array;
}
