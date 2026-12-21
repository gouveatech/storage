<?php
declare(strict_types=1);

/**
 * Proves the distributed package works in a clean Composer consumer: archives the repository exactly as a dist
 * ZIP would be (honouring export-ignore), installs that archive in a temporary project, and runs the examples from
 * the installed copy. Usage: php scripts/consumer-check.php
 */

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-storage-consumer-' . bin2hex(random_bytes(4));
mkdir($work . DIRECTORY_SEPARATOR . 'app', 0700, true);

function run(array $command, string $cwd): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        fwrite(STDERR, "Could not start: {$command[0]}\n");
        exit(2);
    }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out];
}

function fail(string $message, string $output = ''): never
{
    fwrite(STDERR, $message . "\n" . $output . "\n");
    exit(1);
}

/** The full path of the Composer launcher (a bare name does not resolve reliably through proc_open on Windows). */
function locateComposer(): string
{
    $names = PHP_OS_FAMILY === 'Windows' ? ['composer.bat', 'composer.cmd', 'composer.exe'] : ['composer'];
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        foreach ($names as $name) {
            $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
            if ($directory !== '' && is_file($candidate)) {
                return $candidate;
            }
        }
    }
    fail('Composer was not found on PATH.');
}

$composer = locateComposer();
[$code, $out] = run([$composer, 'archive', '--format=zip', '--dir=' . $work, '--file=storage', '--no-interaction'], $root);
$zip = $work . DIRECTORY_SEPARATOR . 'storage.zip';
if ($code !== 0 || !is_file($zip)) {
    fail('composer archive failed', $out);
}

$metadata = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$package = [
    'name' => $metadata['name'],
    'version' => '0.1.0',
    'dist' => ['type' => 'zip', 'url' => $zip],
    'require' => $metadata['require'],
    'autoload' => $metadata['autoload'],
];
$consumer = [
    'name' => 'consumer/check',
    'repositories' => [['type' => 'package', 'package' => $package]],
    'require' => ['gouveatech/storage' => '0.1.0', 'nyholm/psr7' => '^1.8', 'psr/http-client' => '^1.0', 'psr/http-factory' => '^1.0'],
    'minimum-stability' => 'dev',
    'prefer-stable' => true,
    'config' => ['allow-plugins' => false],
];
file_put_contents($work . '/app/composer.json', json_encode($consumer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = run([$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist'], $work . '/app');
if ($code !== 0) {
    fail('consumer install failed', $out);
}

$installed = $work . '/app/vendor/gouveatech/storage';
foreach (['src/StorageInterface.php', 'examples/standalone.php', 'README.md', 'LICENSE', 'SECURITY.md'] as $expected) {
    if (!is_file($installed . '/' . $expected)) {
        fail('missing from the distributed package: ' . $expected);
    }
}
foreach (['tests', 'benchmarks', 'scripts', '.github', 'phpunit.xml.dist', 'composer.lock'] as $unexpected) {
    if (file_exists($installed . '/' . $unexpected)) {
        fail('must not be distributed: ' . $unexpected);
    }
}

$markers = [
    'standalone.php' => 'standalone example ok',
    'upload-psr7.php' => 'upload example ok',
    'tenant-private.php' => 'tenant example ok',
    'download-stream.php' => 'download example ok',
    'signed-url.php' => 'signed url example ok',
    's3-compatible.php' => 's3 example skipped',
];
foreach ($markers as $example => $marker) {
    [$code, $out] = run([PHP_BINARY, $installed . '/examples/' . $example], $work . '/app');
    $accepted = $example === 's3-compatible.php' ? ['s3 example skipped', 's3 example ok'] : [$marker];
    $matched = array_filter($accepted, static fn (string $text): bool => str_contains($out, $text));
    if ($code !== 0 || $matched === []) {
        fail('example failed from the installed package: ' . $example, $out);
    }
    echo "ok  {$example}\n";
}

[$code, $out] = run([PHP_BINARY, __DIR__ . '/release-homologation.php', $work . '/app'], $work . '/app');
echo $out;
if ($code !== 0) {
    fail('release homologation failed against the installed package', $out);
}

echo "consumer check passed\n";

$remove = static function (string $path) use (&$remove): void {
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $remove($path . DIRECTORY_SEPARATOR . $entry);
        }
    }
    @rmdir($path);
};
$remove($work);
