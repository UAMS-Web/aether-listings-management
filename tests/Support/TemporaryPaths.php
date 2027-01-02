<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\People\ListingsManagement\Tests\Support;

use Illuminate\Filesystem\Filesystem;

/**
 * Files and directories a test writes outside the repository, removed when the test ends.
 */
final class TemporaryPaths
{
    /**
     * The paths handed out since the last removal.
     *
     * @var list<string>
     */
    private static array $paths = [];

    /**
     * Name a path of this test's own in the system temporary directory. Nothing is created there.
     *
     * @param  string  $prefix  What the name starts with.
     * @param  string  $suffix  What the name ends with, such as a file extension.
     * @return string The path.
     */
    public static function make(string $prefix, string $suffix = ''): string
    {
        return self::$paths[] = sys_get_temp_dir().'/'.uniqid($prefix.'-', true).$suffix;
    }

    /**
     * Remove what was written at every path handed out.
     */
    public static function removeAll(): void
    {
        $files = new Filesystem;

        foreach (self::$paths as $path) {
            if ($files->isDirectory($path)) {
                $files->deleteDirectory($path);
            } elseif ($files->exists($path)) {
                $files->delete($path);
            }
        }

        self::$paths = [];
    }
}
