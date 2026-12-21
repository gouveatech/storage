<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Upload;

use GouveaTech\Storage\StoragePath;

/** Result of an accepted upload. `clientFilename` is informational only: sanitized, never used as a path. */
final class StoredUpload
{
    public function __construct(
        public readonly StoragePath $path,
        public readonly int $size,
        public readonly string $mimeType,
        public readonly string $extension,
        public readonly string $sha256,
        public readonly ?string $clientFilename,
    ) {
    }
}
