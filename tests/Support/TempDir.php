<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Support;

/** Creates and removes a throw-away directory tree. */
final class TempDir
{
    public static function create(string $label = 'gt-storage'): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $label . '-' . bin2hex(random_bytes(6));
        mkdir($path, 0700, true);

        return $path;
    }

    public static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path . DIRECTORY_SEPARATOR . $entry);
            }
        }
        if (!@rmdir($path) && PHP_OS_FAMILY === 'Windows') {
            @exec('rmdir /S /Q ' . escapeshellarg($path) . ' 2>NUL');
        }
    }

    /** Whether this process may create symbolic links (false on unprivileged Windows). */
    public static function canSymlink(): bool
    {
        $dir = self::create('gt-symlink-probe');
        $ok = @symlink($dir, $dir . DIRECTORY_SEPARATOR . 'l');
        self::remove($dir);

        return $ok;
    }
}
