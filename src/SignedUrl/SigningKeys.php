<?php
declare(strict_types=1);

namespace GouveaTech\Storage\SignedUrl;

use GouveaTech\Storage\Exception\InvalidConfigurationException;
use LogicException;

/** Named HMAC keys for signed URLs. One key signs; every listed key verifies, which allows rotation. */
final class SigningKeys
{
    public const MIN_KEY_BYTES = 32;

    /** @var array<string, string> */
    private readonly array $keys;

    /** @param array<array-key, mixed> $keys key id => secret of at least 32 bytes (use random_bytes) */
    public function __construct(private readonly string $activeId, array $keys)
    {
        $checked = [];
        foreach ($keys as $id => $secret) {
            $id = (string) $id;
            if (preg_match('/\A[a-z0-9]{1,16}\z/D', $id) !== 1 || !is_string($secret) || strlen($secret) < self::MIN_KEY_BYTES) {
                throw new InvalidConfigurationException('Signing keys need a short alphanumeric id and at least 32 secret bytes.');
            }
            $checked[$id] = $secret;
        }
        if (!isset($checked[$activeId])) {
            throw new InvalidConfigurationException('The active signing key id is not among the configured keys.');
        }
        $this->keys = $checked;
    }

    public function activeId(): string
    {
        return $this->activeId;
    }

    public function secret(string $id): ?string
    {
        return $this->keys[$id] ?? null;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['activeId' => $this->activeId, 'keys' => '[redacted]'];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('Signing keys must not be serialized.');
    }
}
