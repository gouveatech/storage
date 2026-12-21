<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use DateTimeImmutable;
use DateTimeZone;

/** A controllable clock for tests and replay-window experiments. */
final class FixedClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(DateTimeImmutable|string $now = '2026-01-01T00:00:00+00:00')
    {
        $this->now = $now instanceof DateTimeImmutable ? $now : new DateTimeImmutable($now, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify(sprintf('%+d seconds', $seconds));
    }

    public function set(DateTimeImmutable $now): void
    {
        $this->now = $now;
    }
}
