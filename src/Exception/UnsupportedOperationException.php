<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** The driver cannot provide the requested capability (see Capabilities). */
class UnsupportedOperationException extends StorageException implements StorageExceptionInterface
{
}
