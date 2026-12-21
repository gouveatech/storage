<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** A logical storage path or prefix is not acceptable. */
class InvalidPathException extends \InvalidArgumentException implements StorageExceptionInterface
{
}
