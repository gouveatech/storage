<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** A remote server answered with a malformed or unexpected response. */
class InvalidResponseException extends StorageException implements StorageExceptionInterface
{
}
