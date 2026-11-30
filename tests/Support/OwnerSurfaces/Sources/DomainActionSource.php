<?php

namespace Tests\Support\OwnerSurfaces\Sources;

use App\Domain\Lists\Projections\ListProjection;
use ReflectionClass;
use Tests\Support\OwnerSurfaces\SurfaceSource;

/**
 * Every domain Action ("action:<Class>") and every ListProjection method ("projection:<method>").
 */
final class DomainActionSource implements SurfaceSource
{
    public function discover(): array
    {
        $keys = [];
        foreach (glob(app_path('Domain/Lists/Actions/*.php')) ?: [] as $file) {
            $keys[] = 'action:'.basename($file, '.php');
        }
        foreach ((new ReflectionClass(ListProjection::class))->getMethods() as $method) {
            $keys[] = 'projection:'.$method->getName();
        }

        return $keys;
    }
}
