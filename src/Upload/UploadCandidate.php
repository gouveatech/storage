<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Upload;

/** What the handler established about an upload before it is stored (all values come from the bytes, not the client). */
final class UploadCandidate
{
    public function __construct(
        public readonly int $size,
        public readonly string $detectedMimeType,
        public readonly string $extension,
        public readonly string $sha256,
    ) {
    }
}
