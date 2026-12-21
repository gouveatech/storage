<?php
declare(strict_types=1);

namespace GouveaTech\Storage\S3;

use GouveaTech\Storage\Exception\InvalidConfigurationException;

/**
 * Connection settings for an S3-compatible service. The endpoint is trusted configuration, never request input.
 * Network policy (which addresses may be contacted, redirects, timeouts, response limits) belongs to the injected
 * PSR-18 client; with gouveatech/http-client use a `DestinationPolicy` and keep redirects disabled.
 */
final class S3Config
{
    public const MIN_PART_SIZE = 5242880;
    public const MAX_PART_SIZE = 5368709120;
    public const MAX_PARTS = 10000;

    public readonly string $scheme;
    public readonly string $host;
    public readonly ?int $port;

    public function __construct(
        string $endpoint,
        public readonly string $region,
        public readonly string $bucket,
        public readonly S3Credentials $credentials,
        public readonly bool $pathStyle = true,
        bool $allowInsecureHttp = false,
        /** Size of each buffered chunk; also the largest object written with a single PUT. */
        public readonly int $partSize = 8388608,
        /** Whether the service honours `If-None-Match: *` on PUT (needed for atomic no-clobber writes). */
        public readonly bool $conditionalWrites = false,
        /** Prefix prepended to every key inside the bucket, for example `app/`; empty for none. */
        public readonly string $keyPrefix = '',
    ) {
        $parts = parse_url($endpoint);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
            || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint) === 1
        ) {
            throw new InvalidConfigurationException('The S3 endpoint must be an origin such as https://s3.example.com.');
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && !($scheme === 'http' && $allowInsecureHttp)) {
            throw new InvalidConfigurationException('The S3 endpoint must use https unless insecure HTTP is explicitly allowed.');
        }
        $host = strtolower($parts['host']);
        if (preg_match('/\A(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)*|\[[0-9a-f:.]+\])\z/D', $host) !== 1) {
            throw new InvalidConfigurationException('The S3 endpoint host is invalid.');
        }
        $port = $parts['port'] ?? null;
        if ($port !== null && $port < 1) {
            throw new InvalidConfigurationException('The S3 endpoint port is invalid.');
        }
        if (preg_match('/\A[a-z0-9][a-z0-9\-]{1,62}\z/D', $region) !== 1) {
            throw new InvalidConfigurationException('The S3 region is invalid.');
        }
        if (preg_match('/\A[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]\z/D', $bucket) !== 1 || str_contains($bucket, '..')) {
            throw new InvalidConfigurationException('The S3 bucket name is invalid.');
        }
        if (!$pathStyle && str_contains($bucket, '.') && $scheme === 'https') {
            throw new InvalidConfigurationException('Virtual-hosted style over https cannot use bucket names containing dots (certificate mismatch).');
        }
        if ($partSize < self::MIN_PART_SIZE || $partSize > self::MAX_PART_SIZE) {
            throw new InvalidConfigurationException('The part size must be between 5 MiB and 5 GiB.');
        }
        if ($keyPrefix !== '' && preg_match('#\A(?:[A-Za-z0-9._\-]+/)+\z#D', $keyPrefix) !== 1) {
            throw new InvalidConfigurationException('The key prefix must look like "app/" or "a/b/".');
        }
        $this->scheme = $scheme;
        $this->host = $host;
        $this->port = $port;
    }

    /** The authority used in URLs and signed in the Host header. */
    public function authority(): string
    {
        $host = $this->pathStyle ? $this->host : $this->bucket . '.' . $this->host;
        $default = $this->scheme === 'https' ? 443 : 80;

        return $this->port === null || $this->port === $default ? $host : $host . ':' . $this->port;
    }

    /** The URI path (already percent-encoded) of an object key; `''` addresses the bucket. */
    public function objectPath(string $key): string
    {
        $encoded = $key === '' ? '' : implode('/', array_map('rawurlencode', explode('/', $key)));
        $path = $this->pathStyle ? '/' . $this->bucket . ($encoded === '' ? '' : '/' . $encoded) : '/' . $encoded;

        return $path;
    }

    public function baseUrl(): string
    {
        return $this->scheme . '://' . $this->authority();
    }
}
