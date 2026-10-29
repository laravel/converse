<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use FilesystemIterator;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use SplFileInfo;

use function Orchestra\Sidekick\Filesystem\join_paths;
use function Orchestra\Testbench\default_skeleton_path;
use function Orchestra\Testbench\package_path;

trait UsesOwnApplicationSkeleton
{
    public static function applicationBasePath(): string
    {
        return join_paths(sys_get_temp_dir(), 'converse-skeleton-'.(getenv('TEST_TOKEN') ?: getmypid()));
    }

    public static function copyApplicationSkeleton(): void
    {
        static::removeApplicationSkeleton();

        $filesystem = new Filesystem;

        $filesystem->ensureDirectoryExists(static::applicationBasePath());

        foreach (new FilesystemIterator((string) default_skeleton_path()) as $entry) {
            static::copySkeletonEntry($filesystem, $entry);
        }

        $filesystem->link(package_path('vendor'), join_paths(static::applicationBasePath(), 'vendor'));
    }

    protected static function copySkeletonEntry(Filesystem $filesystem, SplFileInfo $entry): void
    {
        if ($entry->getFilename() === 'vendor') {
            return;
        }

        $destination = join_paths(static::applicationBasePath(), $entry->getFilename());

        if ($entry->getFilename() === 'storage') {
            static::createStorageDirectories($filesystem, $destination);

            return;
        }

        $copied = $entry->isDir()
            ? $filesystem->copyDirectory($entry->getPathname(), $destination)
            : $filesystem->copy($entry->getPathname(), $destination);

        if (! $copied) {
            throw new RuntimeException("Unable to copy [{$entry->getPathname()}] into the application skeleton.");
        }
    }

    protected static function createStorageDirectories(Filesystem $filesystem, string $storage): void
    {
        foreach (['app/public', 'framework/cache/data', 'framework/sessions', 'framework/testing', 'framework/views', 'logs'] as $directory) {
            $filesystem->ensureDirectoryExists(join_paths($storage, $directory));
        }
    }

    public static function removeApplicationSkeleton(): void
    {
        (new Filesystem)->deleteDirectory(static::applicationBasePath());
    }
}
