<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** The file exists or may exist, but the operation was refused: permissions, unsafe path component, or a server 403. */
class AccessDeniedException extends StorageException implements StorageExceptionInterface
{
}
