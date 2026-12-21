<?php
declare(strict_types=1);

namespace GouveaTech\Storage\S3;

use GouveaTech\Storage\Exception\InvalidConfigurationException;
use LogicException;

/** Access key pair for an S3-compatible service. It never appears in dumps, strings or serialized data. */
final class S3Credentials
{
    public function __construct(
        public readonly string $accessKeyId,
        private readonly string $secretAccessKey,
        private readonly ?string $sessionToken = null,
    ) {
        if (preg_match('/\A[A-Za-z0-9_\-.]{1,128}\z/D', $accessKeyId) !== 1
            || $secretAccessKey === '' || strlen($secretAccessKey) > 256 || preg_match('/[\x00-\x20\x7f]/', $secretAccessKey) === 1
            || ($sessionToken !== null && (strlen($sessionToken) > 4096 || preg_match('/[\x00-\x20\x7f]/', $sessionToken) === 1))
        ) {
            throw new InvalidConfigurationException('The S3 credentials are malformed.');
        }
    }

    public function secretAccessKey(): string
    {
        return $this->secretAccessKey;
    }

    public function sessionToken(): ?string
    {
        return $this->sessionToken;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['accessKeyId' => $this->accessKeyId, 'secretAccessKey' => '[redacted]'];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('S3 credentials must not be serialized.');
    }
}
