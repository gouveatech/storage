<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** A configured size limit was exceeded. */
class FileTooLargeException extends StorageException implements StorageExceptionInterface
{
}
