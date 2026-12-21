<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** The backend could not be reached or failed (I/O error, timeout, HTTP 5xx). The operation may be retried. */
class StorageUnavailableException extends StorageException implements StorageExceptionInterface
{
}
