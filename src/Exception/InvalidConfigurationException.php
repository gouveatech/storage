<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

/** A driver, policy or option was configured with an unsafe or inconsistent value. */
class InvalidConfigurationException extends \InvalidArgumentException implements StorageExceptionInterface
{
}
