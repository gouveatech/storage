<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** Base class for runtime storage failures. Messages never contain credentials or signed URLs. */
class StorageException extends \RuntimeException implements StorageExceptionInterface
{
}
