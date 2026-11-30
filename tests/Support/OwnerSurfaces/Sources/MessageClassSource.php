<?php

namespace Tests\Support\OwnerSurfaces\Sources;

use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Tests\Support\OwnerSurfaces\SurfaceSource;

/**
 * Every concrete Mailable ("mail:<FQCN>") and Notification, which carries push payloads
 * ("notification:<FQCN>"), under app/.
 */
final class MessageClassSource implements SurfaceSource
{
    public function discover(): array
    {
        $keys = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen(app_path()) + 1, -4);
            $class = 'App\\'.str_replace('/', '\\', $relative);
            if (! class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }
            if ($reflection->isSubclassOf(Mailable::class)) {
                $keys[] = 'mail:'.$class;
            } elseif ($reflection->isSubclassOf(Notification::class)) {
                $keys[] = 'notification:'.$class;
            }
        }

        return $keys;
    }
}
