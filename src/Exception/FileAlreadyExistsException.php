<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** A no-overwrite write found an existing file. */
class FileAlreadyExistsException extends StorageException implements StorageExceptionInterface
{
}
