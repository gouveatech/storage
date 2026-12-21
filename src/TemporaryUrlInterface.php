<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use DateTimeInterface;

/**
 * Optional capability: time-limited URLs. A temporary URL is a bearer credential; anyone holding it can perform the
 * authorized operation until it expires.
 */
interface TemporaryUrlInterface
{
    public function temporaryUrl(
        StoragePath|string $path,
        DateTimeInterface $expiresAt,
        SignedOperation $operation = SignedOperation::Read,
    ): SignedUrl;
}
