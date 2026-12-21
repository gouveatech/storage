<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Support;

use GouveaTech\HttpClient\ClientOptions;
use GouveaTech\HttpClient\CurlClient;
use GouveaTech\HttpClient\DestinationPolicy;
use GouveaTech\Storage\S3\S3Config;
use GouveaTech\Storage\S3\S3Credentials;
use GouveaTech\Storage\S3\S3Storage;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Assert;

/**
 * Connection to a real S3-compatible server for integration tests. Configure with GT_S3_ENDPOINT, GT_S3_ACCESS_KEY,
 * GT_S3_SECRET_KEY, GT_S3_BUCKET (and optionally GT_S3_REGION). With GT_REQUIRE_S3=1 a missing server is a failure,
 * which is how CI proves the S3 tests really ran.
 */
final class S3Env
{
    public static function enabled(): bool
    {
        return getenv('GT_S3_ENDPOINT') !== false && getenv('GT_S3_ENDPOINT') !== '';
    }

    public static function requireOrSkip(): void
    {
        if (self::enabled()) {
            return;
        }
        if (getenv('GT_REQUIRE_S3') === '1') {
            Assert::fail('GT_REQUIRE_S3=1 but GT_S3_ENDPOINT is not set: the S3 integration suite did not run.');
        }
        Assert::markTestSkipped('No S3-compatible server configured (set GT_S3_ENDPOINT).');
    }

    public static function config(string $keyPrefix = '', ?int $partSize = null, bool $pathStyle = true, ?string $secret = null, bool $conditional = false): S3Config
    {
        $endpoint = (string) getenv('GT_S3_ENDPOINT');

        return new S3Config(
            $endpoint,
            (string) (getenv('GT_S3_REGION') ?: 'us-east-1'),
            (string) (getenv('GT_S3_BUCKET') ?: 'gt-storage-test'),
            new S3Credentials((string) getenv('GT_S3_ACCESS_KEY'), $secret ?? (string) getenv('GT_S3_SECRET_KEY')),
            pathStyle: $pathStyle,
            allowInsecureHttp: str_starts_with($endpoint, 'http://'),
            partSize: $partSize ?? S3Config::MIN_PART_SIZE,
            conditionalWrites: $conditional,
            keyPrefix: $keyPrefix,
        );
    }

    public static function client(int $maxResponseBytes = 67108864): CurlClient
    {
        $factory = new Psr17Factory();
        $parts = parse_url((string) getenv('GT_S3_ENDPOINT')) ?: [];
        $scheme = (string) ($parts['scheme'] ?? 'http');
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        return new CurlClient(
            $factory,
            $factory,
            $factory,
            new ClientOptions(timeoutMs: 60000, maxRequestBytes: 134217728, maxResponseBytes: $maxResponseBytes),
            new DestinationPolicy([$scheme], [$host], [$port], false),
        );
    }

    public static function storage(string $keyPrefix = '', ?int $partSize = null, ?string $secret = null, bool $conditional = false): S3Storage
    {
        $factory = new Psr17Factory();

        return new S3Storage(self::config($keyPrefix, $partSize, secret: $secret, conditional: $conditional), self::client(), $factory, $factory);
    }

    public static function uniquePrefix(): string
    {
        return 't' . bin2hex(random_bytes(6)) . '/';
    }
}
