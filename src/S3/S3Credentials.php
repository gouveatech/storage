<?php
declare(strict_types=1);

namespace GouveaTech\Storage\S3;

use Closure;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use LogicException;

/**
 * S3 credentials. Debug output redacts all fields and PHP serialization is refused. Secret material is closure-backed
 * so a direct `var_export()` does not expose it; reflection and arbitrary inspection of process memory remain outside
 * this protection. The access key id is a non-secret public identifier retained for API compatibility.
 */
final class S3Credentials
{
    /** @var Closure(): array{secret: string, sessionToken: ?string} */
    private readonly Closure $credentialMaterial;

    public function __construct(
        public readonly string $accessKeyId,
        string $secretAccessKey,
        ?string $sessionToken = null,
    ) {
        if (preg_match('/\A[A-Za-z0-9_\-.]{1,128}\z/D', $accessKeyId) !== 1
            || $secretAccessKey === '' || strlen($secretAccessKey) > 256 || preg_match('/[\x00-\x20\x7f]/', $secretAccessKey) === 1
            || ($sessionToken !== null && (strlen($sessionToken) > 4096 || preg_match('/[\x00-\x20\x7f]/', $sessionToken) === 1))
        ) {
            throw new InvalidConfigurationException('The S3 credentials are malformed.');
        }
        $this->credentialMaterial = static fn (): array => [
            'secret' => $secretAccessKey,
            'sessionToken' => $sessionToken,
        ];
    }

    public function secretAccessKey(): string
    {
        $material = ($this->credentialMaterial)();

        return $material['secret'];
    }

    public function sessionToken(): ?string
    {
        $material = ($this->credentialMaterial)();

        return $material['sessionToken'];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return [
            'accessKeyId' => '[redacted]',
            'secretAccessKey' => '[redacted]',
            'sessionToken' => '[redacted]',
        ];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('S3 credentials must not be serialized.');
    }
}
