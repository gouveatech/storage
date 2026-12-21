<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Exception;

use Throwable;

/** Marker implemented by every exception this package throws on purpose. */
interface StorageExceptionInterface extends Throwable
{
}
