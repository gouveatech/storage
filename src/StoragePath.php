<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use GouveaTech\Storage\Exception\InvalidPathException;
use Stringable;

/**
 * A validated, relative, logical storage path such as `invoices/2026/a.pdf`.
 *
 * The grammar is the intersection of what Linux, Windows and S3 object keys can represent safely: segments are
 * separated by `/`; there are no empty, `.` or `..` segments, no backslash, control, format (bidi, zero-width) or
 * Windows-forbidden characters, no trailing dot or space, no Windows device names (with any extension chain), and
 * no segment starting with the internal temporary prefix. The root (empty path) exists only as a listing prefix.
 *
 * Names that differ only by case, or by Unicode normalization, are different paths here but can be the same file on
 * case-insensitive filesystems; see THREAT-MODEL.md. When ext-intl is available, non-NFC names are rejected.
 */
final class StoragePath implements Stringable
{
    public const MAX_BYTES = 1024;
    public const MAX_SEGMENT_BYTES = 255;
    public const TEMPORARY_PREFIX = '.gt-storage-';

    private function __construct(private readonly string $value)
    {
    }

    public static function from(self|string $path): self
    {
        return $path instanceof self ? $path : self::of($path);
    }

    /** A non-empty file path. */
    public static function of(string $path): self
    {
        if ($path === '') {
            throw new InvalidPathException('A storage path must not be empty.');
        }
        self::validate($path);

        return new self($path);
    }

    /** The empty prefix: everything in the storage. */
    public static function root(): self
    {
        return new self('');
    }

    /** A directory-like prefix; the empty string is the root. */
    public static function prefix(string $prefix): self
    {
        if ($prefix === '') {
            return self::root();
        }
        self::validate($prefix);

        return new self($prefix);
    }

    public function value(): string
    {
        return $this->value;
    }

    public function isRoot(): bool
    {
        return $this->value === '';
    }

    /** @return list<string> */
    public function segments(): array
    {
        return $this->value === '' ? [] : explode('/', $this->value);
    }

    public function name(): string
    {
        $segments = $this->segments();

        return $segments === [] ? '' : $segments[array_key_last($segments)];
    }

    public function parent(): self
    {
        $position = strrpos($this->value, '/');

        return new self($position === false ? '' : substr($this->value, 0, $position));
    }

    /** Appends already-validated relative segments to this path. */
    public function join(self|string $child): self
    {
        $child = self::from($child);
        if ($child->isRoot()) {
            return $this;
        }
        $joined = $this->value === '' ? $child->value : $this->value . '/' . $child->value;
        self::validate($joined);

        return new self($joined);
    }

    public function extension(): string
    {
        $name = $this->name();
        $dot = strrpos($name, '.');

        return $dot === false || $dot === 0 ? '' : strtolower(substr($name, $dot + 1));
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    private static function validate(string $path): void
    {
        if (strlen($path) > self::MAX_BYTES) {
            throw new InvalidPathException('The storage path is too long.');
        }
        if (preg_match('//u', $path) !== 1) {
            throw new InvalidPathException('The storage path must be valid UTF-8.');
        }
        if (preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\\\\:*?"<>|]/u', $path) === 1) {
            throw new InvalidPathException('The storage path contains a control, format or forbidden character.');
        }
        if (class_exists(\Normalizer::class) && !\Normalizer::isNormalized($path, \Normalizer::FORM_C)) {
            throw new InvalidPathException('The storage path must be Unicode NFC normalized.');
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidPathException('The storage path has an empty, dot or traversal segment.');
            }
            if (strlen($segment) > self::MAX_SEGMENT_BYTES) {
                throw new InvalidPathException('A storage path segment is too long.');
            }
            if (str_ends_with($segment, '.') || str_ends_with($segment, ' ') || str_starts_with($segment, ' ')) {
                throw new InvalidPathException('A storage path segment must not start with a space or end with a dot or space.');
            }
            if (str_starts_with($segment, self::TEMPORARY_PREFIX)) {
                throw new InvalidPathException('A storage path segment uses the reserved temporary prefix.');
            }
            $stem = strtolower(explode('.', $segment, 2)[0]);
            if (preg_match('/\A(?:con|prn|aux|nul|com[0-9\x{00B9}\x{00B2}\x{00B3}]|lpt[0-9\x{00B9}\x{00B2}\x{00B3}]|conin\$|conout\$)\z/u', rtrim($stem)) === 1) {
                throw new InvalidPathException('A storage path segment is a reserved Windows device name.');
            }
        }
    }
}
