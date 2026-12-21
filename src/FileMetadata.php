<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use DateTimeImmutable;

/** What a driver can say about one stored file. `null` means "not known to this driver or call". */
final class FileMetadata
{
    /** @param array<string, string> $userMetadata */
    public function __construct(
        public readonly StoragePath $path,
        public readonly int $size,
        public readonly ?DateTimeImmutable $lastModified = null,
        public readonly ?string $mimeType = null,
        public readonly ?string $etag = null,
        public readonly array $userMetadata = [],
    ) {
    }
}
