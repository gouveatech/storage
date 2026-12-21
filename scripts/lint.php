<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$directories = ['src', 'tests', 'examples', 'scripts', 'benchmarks'];
$failures = [];

foreach ($directories as $directory) {
    $path = $root . DIRECTORY_SEPARATOR . $directory;
    if (!is_dir($path)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
            continue;
        }
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-l', $file->getPathname()],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            fwrite(STDERR, "Could not start PHP lint process.\n");
            exit(2);
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0) {
            $failures[] = $file->getPathname() . "\n" . trim((string) $stdout . "\n" . (string) $stderr);
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

fwrite(STDOUT, "PHP lint passed.\n");
