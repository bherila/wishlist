<?php

namespace Tests\Support\OwnerSurfaces;

use LogicException;

/** Loads every SurfaceSource and SurfaceRegistrations class in Sources/ and Registrations/. */
final class OwnerSurfaceRegistry
{
    /** @return list<string> */
    public static function discovered(): array
    {
        $keys = [];
        foreach (self::instances('Sources', SurfaceSource::class) as $source) {
            array_push($keys, ...$source->discover());
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    /** @return array<string, OwnerSurface> */
    public static function registered(): array
    {
        $surfaces = [];
        foreach (self::instances('Registrations', SurfaceRegistrations::class) as $registrations) {
            foreach ($registrations->surfaces() as $key => $surface) {
                if (isset($surfaces[$key])) {
                    throw new LogicException("Owner surface [{$key}] is registered twice.");
                }
                $surfaces[$key] = $surface;
            }
        }
        ksort($surfaces);

        return $surfaces;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $interface
     * @return list<T>
     */
    private static function instances(string $directory, string $interface): array
    {
        $instances = [];
        foreach (glob(__DIR__.'/'.$directory.'/*.php') ?: [] as $file) {
            $class = __NAMESPACE__.'\\'.$directory.'\\'.basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, $interface)) {
                $instances[] = new $class;
            }
        }

        return $instances;
    }
}
