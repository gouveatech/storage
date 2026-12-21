<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GouveaTech\HttpClient\ClientOptions;
use GouveaTech\HttpClient\CurlClient;
use GouveaTech\HttpClient\DestinationPolicy;
use GouveaTech\Storage\S3\S3Config;
use GouveaTech\Storage\S3\S3Credentials;
use GouveaTech\Storage\S3\S3Storage;
use Nyholm\Psr7\Factory\Psr17Factory;

$endpoint = getenv('GT_S3_ENDPOINT');
if ($endpoint === false || $endpoint === '' || !class_exists(CurlClient::class) || !class_exists(Psr17Factory::class)) {
    echo "s3 example skipped: set GT_S3_ENDPOINT, GT_S3_ACCESS_KEY, GT_S3_SECRET_KEY, GT_S3_BUCKET and install gouveatech/http-client + nyholm/psr7\n";
    exit(0);
}

$parts = parse_url($endpoint);
$scheme = (string) ($parts['scheme'] ?? 'https');
$host = (string) ($parts['host'] ?? '');
$port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

$config = new S3Config(
    $endpoint,
    getenv('GT_S3_REGION') ?: 'us-east-1',
    (string) getenv('GT_S3_BUCKET'),
    new S3Credentials((string) getenv('GT_S3_ACCESS_KEY'), (string) getenv('GT_S3_SECRET_KEY')),
    allowInsecureHttp: $scheme === 'http',
    keyPrefix: 'example-' . bin2hex(random_bytes(4)) . '/',
);

$factory = new Psr17Factory();
// The HTTP client decides which networks may be contacted. An exact host allowlist is required for private/local endpoints.
$client = new CurlClient($factory, $factory, $factory, new ClientOptions(timeoutMs: 30000, maxResponseBytes: 33554432), new DestinationPolicy([$scheme], [$host], [$port], false));
$s3 = new S3Storage($config, $client, $factory, $factory);

$s3->write('hello.txt', 'hello s3');
echo 'read: ', $s3->read('hello.txt'), PHP_EOL;
echo 'presigned (log-safe): ', $s3->temporaryUrl('hello.txt', (new DateTimeImmutable())->modify('+5 minutes')), PHP_EOL;
$s3->delete('hello.txt');
echo "s3 example ok\n";
