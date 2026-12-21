<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** The addressed file does not exist (authoritative answer from the driver). */
class FileNotFoundException extends StorageException implements StorageExceptionInterface
{
}
