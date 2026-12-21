<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use GouveaTech\Storage\Exception\InvalidConfigurationException;

/** Immutable options for write, writeStream, copy and move. */
final class WriteOptions
{
    /** @var array<string, string> */
    public readonly array $userMetadata;

    /** @param array<array-key, mixed> $userMetadata lower-case ASCII names (`a-z0-9-`, max 64) and printable ASCII values (max 512) */
    public function __construct(
        public readonly bool $overwrite = true,
        public readonly ?string $mimeType = null,
        array $userMetadata = [],
        public readonly ?int $maxBytes = null,
    ) {
        if ($mimeType !== null && preg_match('#\A[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}\z#D', $mimeType) !== 1) {
            throw new InvalidConfigurationException('The MIME type option is not a valid media type.');
        }
        if ($maxBytes !== null && $maxBytes < 0) {
            throw new InvalidConfigurationException('The maximum size must not be negative.');
        }
        $checked = [];
        foreach ($userMetadata as $name => $value) {
            if (!is_string($name) || !is_string($value)
                || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $name) !== 1
                || preg_match('/\A[\x20-\x7E]{0,512}\z/D', $value) !== 1
            ) {
                throw new InvalidConfigurationException('User metadata names and values must be restricted ASCII strings.');
            }
            $checked[$name] = $value;
        }
        if (count($checked) > 32) {
            throw new InvalidConfigurationException('At most 32 user metadata entries are allowed.');
        }
        ksort($checked, SORT_STRING);
        $this->userMetadata = $checked;
    }
}
