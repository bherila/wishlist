<?php

namespace Tests\Support\OwnerSurfaces\Sources;

use App\Push\PushPayload;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Tests\Support\OwnerSurfaces\SurfaceSource;

/**
 * What sends notifications: every push payload builder ("push:<FQCN>", implementations of
 * App\Push\PushPayload under app/), every event listener under app/Listeners
 * ("listener:<FQCN>") and every queued job under app/Jobs ("job:<FQCN>"). A new listener or
 * job that mails or pushes therefore has to be classified, and its probe shows what it
 * delivers to the census list's owners.
 */
final class NotificationSource implements SurfaceSource
{
    public function discover(): array
    {
        $keys = [];
        foreach (self::classesUnder(app_path()) as $class) {
            $reflection = new ReflectionClass($class);
            if ($reflection->isInstantiable() && $reflection->implementsInterface(PushPayload::class)) {
                $keys[] = 'push:'.$class;
            }
        }
        foreach (['Listeners' => 'listener', 'Jobs' => 'job'] as $directory => $prefix) {
            foreach (self::classesUnder(app_path($directory)) as $class) {
                if ((new ReflectionClass($class))->isInstantiable()) {
                    $keys[] = $prefix.':'.$class;
                }
            }
        }

        return $keys;
    }

    /** @return list<class-string> */
    private static function classesUnder(string $path): array
    {
        if (! is_dir($path)) {
            return [];
        }
        $classes = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\'.str_replace('/', '\\', substr($file->getPathname(), strlen(app_path()) + 1, -4));
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
