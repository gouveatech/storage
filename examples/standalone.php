<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GouveaTech\Storage\ListOptions;
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\WriteOptions;

// The root is explicit configuration. It must exist (or be created on purpose) and is never derived from user input.
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-storage-example-' . bin2hex(random_bytes(4));
$storage = new LocalStorage($root, createRoot: true);

$storage->write('reports/2026/summary.txt', "hello storage\n", new WriteOptions(mimeType: 'text/plain'));
$storage->copy('reports/2026/summary.txt', 'reports/2026/summary-copy.txt');
$storage->move('reports/2026/summary-copy.txt', 'archive/summary.txt');

echo 'read: ', trim($storage->read('reports/2026/summary.txt')), PHP_EOL;
echo 'size: ', $storage->size('archive/summary.txt'), PHP_EOL;
foreach ($storage->list(null, new ListOptions(limit: 100))->files as $file) {
    echo 'file: ', $file->path->value(), ' (', $file->size, " bytes)\n";
}

// Streams keep memory flat for large files.
$source = fopen('php://temp', 'w+b');
if ($source === false) {
    exit(1);
}
fwrite($source, str_repeat('x', 1_000_000));
rewind($source);
$storage->writeStream('big/blob.bin', $source);
fclose($source);
echo 'big size: ', $storage->size('big/blob.bin'), PHP_EOL;

$storage->delete('big/blob.bin');
echo 'exists after delete: ', var_export($storage->exists('big/blob.bin'), true), PHP_EOL;

// Cleanup of the example directory (the package itself never deletes directories).
foreach (['reports/2026/summary.txt', 'archive/summary.txt'] as $path) {
    $storage->delete($path);
}
echo "standalone example ok\n";
