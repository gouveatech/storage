<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use DateTimeImmutable;
use LogicException;
use Stringable;

/** A temporary URL. Casting or dumping it yields a redacted form so it does not leak into logs by accident. */
final class SignedUrl implements Stringable
{
    public function __construct(private readonly string $url, public readonly DateTimeImmutable $expiresAt)
    {
    }

    /** The full URL including the signature. Treat it as a secret until it expires. */
    public function url(): string
    {
        return $this->url;
    }

    /** The URL without its query string, safe for logs. */
    public function redacted(): string
    {
        $position = strpos($this->url, '?');

        return ($position === false ? $this->url : substr($this->url, 0, $position)) . '?[redacted]';
    }

    public function __toString(): string
    {
        return $this->redacted();
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['url' => $this->redacted(), 'expiresAt' => $this->expiresAt->format(DATE_ATOM)];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('A signed URL must not be serialized.');
    }
}
