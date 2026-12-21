<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GouveaTech\Storage\Local\LocalStorage;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Stream;

if (!class_exists(Stream::class)) {
    echo "download example skipped: needs nyholm/psr7\n";
    exit(0);
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-storage-download-' . bin2hex(random_bytes(4));
$storage = new LocalStorage($root, createRoot: true);
$storage->write('exports/report.csv', "id,name\n1,Ana\n");

// Never trust a path from the request: validate it against your own authorization first, then map it to a logical path.
$path = 'exports/report.csv';
$meta = $storage->metadata($path);
$body = Stream::create($storage->readStream($path));   // streamed, not loaded into memory

$response = (new Psr17Factory())->createResponse(200)
    ->withBody($body)
    ->withHeader('Content-Type', 'text/csv; charset=utf-8')
    ->withHeader('Content-Length', (string) $meta->size)
    ->withHeader('Content-Disposition', 'attachment; filename="report.csv"')
    ->withHeader('X-Content-Type-Options', 'nosniff')
    ->withHeader('Cache-Control', 'private, no-store');

echo $response->getStatusCode(), ' ', $response->getHeaderLine('Content-Length'), " bytes\n";
echo (string) $response->getBody();
$storage->delete($path);
echo "download example ok\n";
