<?php

namespace Tests\Support\OwnerSurfaces\Sources;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Support\OwnerSurfaces\SurfaceSource;

/** Every registered route (web, API, MCP, vendor): "route:<name>", or "route:<METHODS> <uri>" when unnamed. */
final class RouteSource implements SurfaceSource
{
    public function discover(): array
    {
        $keys = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            $keys[] = self::key($route);
        }

        return $keys;
    }

    public static function key(Route $route): string
    {
        $name = $route->getName();

        return 'route:'.($name ?? implode('|', $route->methods()).' '.$route->uri());
    }
}
