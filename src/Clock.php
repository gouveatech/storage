<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use DateTimeImmutable;

/** Injectable time source; every time-dependent feature in this package takes one. */
interface Clock
{
    public function now(): DateTimeImmutable;
}
