<?php
declare(strict_types=1);

/**
 * Reproducible micro-benchmarks. Usage: php benchmarks/run.php [--iterations=N] [--json]
 * S3 transfer numbers are added when GT_S3_ENDPOINT (and credentials) are set.
 * See docs/BENCHMARKS.md for the methodology. Numbers describe this machine only; they are not a comparison.
 */

foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\ListOptions;
use GouveaTech\Storage\SignedOperation;
use GouveaTech\Storage\SignedUrl\SignedUrlService;
use GouveaTech\Storage\SignedUrl\SigningKeys;
use GouveaTech\Storage\StoragePath;
use GouveaTech\Storage\SystemClock;

$iterations = 200;
$asJson = false;
$arguments = is_array($_SERVER['argv'] ?? null) ? array_slice($_SERVER['argv'], 1) : [];
foreach ($arguments as $argument) {
    if (is_string($argument) && str_starts_with($argument, '--iterations=')) {
        $iterations = max(10, (int) substr($argument, 13));
    }
    if ($argument === '--json') {
        $asJson = true;
    }
}

/** @var list<array{name: string, ops: int, seconds: float, per_op_ms: float, mb_per_s: float|null, peak_mb: float}> $results */
$results = [];

$measure = static function (string $name, int $operations, callable $work, ?int $bytes = null) use (&$results): void {
    gc_collect_cycles();
    $start = hrtime(true);
    $work();
    $seconds = (hrtime(true) - $start) / 1e9;
    $results[] = [
        'name' => $name,
        'ops' => $operations,
        'seconds' => round($seconds, 4),
        'per_op_ms' => round($seconds * 1000 / max(1, $operations), 4),
        'mb_per_s' => $bytes === null ? null : round(($bytes / 1048576) / max($seconds, 1e-9), 1),
        'peak_mb' => round(memory_get_peak_usage(false) / 1048576, 2),
    ];
};

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-storage-bench-' . bin2hex(random_bytes(4));
$storage = new LocalStorage($root, createRoot: true);
$small = random_bytes(4096);
$large = 64 * 1048576;

$measure('local write 4 KiB', $iterations, static function () use ($storage, $small, $iterations): void {
    for ($i = 0; $i < $iterations; $i++) {
        $storage->write('small/' . $i . '.bin', $small);
    }
}, $iterations * 4096);
$measure('local read 4 KiB', $iterations, static function () use ($storage, $iterations): void {
    for ($i = 0; $i < $iterations; $i++) {
        $storage->read('small/' . $i . '.bin');
    }
}, $iterations * 4096);
$measure('local copy 4 KiB', $iterations, static function () use ($storage, $iterations): void {
    for ($i = 0; $i < $iterations; $i++) {
        $storage->copy('small/' . $i . '.bin', 'copies/' . $i . '.bin');
    }
}, $iterations * 4096);
$measure('local list (all files, pages of 100)', 1, static function () use ($storage): void {
    $cursor = null;
    do {
        $page = $storage->list('small', new ListOptions(limit: 100, cursor: $cursor));
        $cursor = $page->nextCursor;
    } while ($cursor !== null);
});

$source = fopen('php://temp/maxmemory:1048576', 'w+b');
if ($source === false) {
    exit(1);
}
for ($written = 0; $written < $large; $written += 1048576) {
    fwrite($source, str_repeat('0123456789abcdef', 65536));
}
$measure('local writeStream 64 MiB', 1, static function () use ($storage, $source): void {
    rewind($source);
    $storage->writeStream('large.bin', $source);
}, $large);
fclose($source);
$measure('local readStream 64 MiB (drain)', 1, static function () use ($storage): void {
    $handle = $storage->readStream('large.bin');
    while (!feof($handle)) {
        fread($handle, 65536);
    }
    fclose($handle);
}, $large);

$signer = new SignedUrlService(new SigningKeys('k1', ['k1' => random_bytes(32)]), new SystemClock());
$expires = (new DateTimeImmutable())->modify('+1 hour');
$path = StoragePath::of('invoices/2026/report.pdf');
$measure('sign URL (HMAC-SHA256)', $iterations * 10, static function () use ($signer, $expires, $path, $iterations): void {
    for ($i = 0; $i < $iterations * 10; $i++) {
        $signer->create('https://files.test/d', $path, 'tenants/abc/invoices/2026/report.pdf', SignedOperation::Read, $expires);
    }
});

if (getenv('GT_S3_ENDPOINT') !== false && getenv('GT_S3_ENDPOINT') !== '' && class_exists(GouveaTech\HttpClient\CurlClient::class)) {
    $factory = new Nyholm\Psr7\Factory\Psr17Factory();
    $endpoint = (string) getenv('GT_S3_ENDPOINT');
    $parts = parse_url($endpoint) ?: [];
    $scheme = (string) ($parts['scheme'] ?? 'http');
    $client = new GouveaTech\HttpClient\CurlClient(
        $factory,
        $factory,
        $factory,
        new GouveaTech\HttpClient\ClientOptions(timeoutMs: 120000, maxRequestBytes: 134217728, maxResponseBytes: 134217728),
        new GouveaTech\HttpClient\DestinationPolicy([$scheme], [(string) ($parts['host'] ?? '')], [(int) ($parts['port'] ?? 80)], false),
    );
    $s3 = new GouveaTech\Storage\S3\S3Storage(
        new GouveaTech\Storage\S3\S3Config(
            $endpoint,
            (string) (getenv('GT_S3_REGION') ?: 'us-east-1'),
            (string) getenv('GT_S3_BUCKET'),
            new GouveaTech\Storage\S3\S3Credentials((string) getenv('GT_S3_ACCESS_KEY'), (string) getenv('GT_S3_SECRET_KEY')),
            allowInsecureHttp: $scheme === 'http',
            keyPrefix: 'bench-' . bin2hex(random_bytes(4)) . '/',
        ),
        $client,
        $factory,
        $factory,
    );
    $count = max(10, intdiv($iterations, 4));
    $measure('s3 write 4 KiB (local server)', $count, static function () use ($s3, $small, $count): void {
        for ($i = 0; $i < $count; $i++) {
            $s3->write('small/' . $i . '.bin', $small);
        }
    }, $count * 4096);
    $measure('s3 read 4 KiB (local server)', $count, static function () use ($s3, $count): void {
        for ($i = 0; $i < $count; $i++) {
            $s3->read('small/' . $i . '.bin');
        }
    }, $count * 4096);
    $measure('s3 writeStream 32 MiB, multipart (local server)', 1, static function () use ($s3): void {
        $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($stream === false) {
            return;
        }
        for ($i = 0; $i < 32; $i++) {
            fwrite($stream, str_repeat('abcdefgh', 131072));
        }
        rewind($stream);
        $s3->writeStream('large.bin', $stream);
        fclose($stream);
    }, 32 * 1048576);
    $measure('s3 readStream 32 MiB (local server)', 1, static function () use ($s3): void {
        $handle = $s3->readStream('large.bin');
        while (!feof($handle)) {
            fread($handle, 65536);
        }
        fclose($handle);
    }, 32 * 1048576);
    $measure('s3 list (pages of 100, local server)', 1, static function () use ($s3): void {
        $cursor = null;
        do {
            $page = $s3->list('small', new ListOptions(limit: 100, cursor: $cursor));
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
    });
    foreach ($s3->list()->files as $file) {
        $s3->delete($file->path);
    }
}

// Remove the benchmark tree.
$clean = static function (string $dir) use (&$clean): void {
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $full = $dir . DIRECTORY_SEPARATOR . $entry;
        is_dir($full) && !is_link($full) ? $clean($full) : @unlink($full);
    }
    @rmdir($dir);
};
$clean($root);

$environment = [
    'php' => PHP_VERSION,
    'os' => PHP_OS_FAMILY . ' ' . php_uname('r'),
    'sapi' => PHP_SAPI,
    'opcache' => function_exists('opcache_get_status') && (ini_get('opcache.enable_cli') ?: '0') !== '0' ? 'cli-enabled' : 'cli-disabled',
    'iterations' => $iterations,
    'tmp' => sys_get_temp_dir(),
];

if ($asJson) {
    echo json_encode(['environment' => $environment, 'results' => $results], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}
echo 'Environment: ', json_encode($environment, JSON_THROW_ON_ERROR), PHP_EOL, PHP_EOL;
printf("%-52s %8s %10s %12s %10s %9s\n", 'benchmark', 'ops', 'seconds', 'ms/op', 'MiB/s', 'peak MiB');
foreach ($results as $row) {
    printf(
        "%-52s %8d %10.4f %12.4f %10s %9.2f\n",
        $row['name'],
        $row['ops'],
        $row['seconds'],
        $row['per_op_ms'],
        $row['mb_per_s'] === null ? '-' : number_format($row['mb_per_s'], 1),
        $row['peak_mb'],
    );
}
