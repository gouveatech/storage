<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

/** One page of a listing, in ascending byte order of the full path. */
final class ListPage
{
    /**
     * @param list<FileMetadata> $files
     * @param list<StoragePath> $directories sub-directories of the prefix (non-recursive listings only)
     */
    public function __construct(
        public readonly array $files,
        public readonly array $directories,
        public readonly ?string $nextCursor,
    ) {
    }

    public function isTruncated(): bool
    {
        return $this->nextCursor !== null;
    }
}
