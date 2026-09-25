<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests\Fixtures;

use Illuminate\Filesystem\Filesystem;

use function Orchestra\Testbench\default_skeleton_path;

trait UsesOwnApplicationSkeleton
{
    public static function applicationBasePath(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'converse-skeleton-'.(getenv('TEST_TOKEN') ?: getmypid());
    }

    public static function copyApplicationSkeleton(): void
    {
        static::removeApplicationSkeleton();

        (new Filesystem)->copyDirectory((string) default_skeleton_path(), static::applicationBasePath());
    }

    public static function removeApplicationSkeleton(): void
    {
        (new Filesystem)->deleteDirectory(static::applicationBasePath());
    }
}
