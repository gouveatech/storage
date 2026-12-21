<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Internal;

use finfo;

/** @internal Real, content-based media type detection through ext-fileinfo. */
final class MimeDetector
{
    private static ?finfo $finfo = null;

    private function __construct()
    {
    }

    public static function available(): bool
    {
        return class_exists(finfo::class);
    }

    /** The type of the given leading bytes, or null when fileinfo is missing or cannot decide. */
    public static function detect(string $bytes): ?string
    {
        if (!self::available()) {
            return null;
        }
        self::$finfo ??= new finfo(FILEINFO_MIME_TYPE);
        $type = self::$finfo->buffer($bytes);

        return is_string($type) && $type !== '' ? $type : null;
    }
}
