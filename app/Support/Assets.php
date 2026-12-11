<?php

namespace App\Support;

use Illuminate\Support\Facades\URL;

/**
 * Addresses of the application's own scripts and styles.
 */
final class Assets
{
    /** @var array<string, string> */
    private static array $versions = [];

    /**
     * The address of a file under public/, with a version taken from what is in it.
     *
     * A browser keeps a script for as long as its address stays the same. A version typed
     * by hand stays the same when the file changes and nobody remembers it; this one cannot.
     */
    public static function versioned(string $path): string
    {
        $file = public_path(ltrim($path, '/'));
        self::$versions[$file] ??= is_file($file) ? substr((string) md5_file($file), 0, 10) : '0';

        return URL::asset($path).'?v='.self::$versions[$file];
    }
}
