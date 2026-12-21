<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GouveaTech\Storage\Exception\UploadRejectedException;
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\Upload\UploadHandler;
use GouveaTech\Storage\Upload\UploadPolicy;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\UploadedFile;

if (!class_exists(Nyholm\Psr7\UploadedFile::class) || !class_exists(finfo::class)) {
    echo "upload example skipped: needs nyholm/psr7 and ext-fileinfo\n";
    exit(0);
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-storage-upload-' . bin2hex(random_bytes(4));
$storage = new LocalStorage($root, createRoot: true);
$handler = new UploadHandler(UploadPolicy::images(maxBytes: 1_000_000));

// In a real application $file comes from `ServerRequestInterface::getUploadedFiles()`.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
$good = new UploadedFile((new Psr17Factory())->createStream((string) $png), strlen((string) $png), UPLOAD_ERR_OK, 'avatar.png', 'image/png');
$stored = $handler->handle($good, $storage, 'avatars');
echo 'stored as ', $stored->path->value(), ' (', $stored->mimeType, ', sha256 ', substr($stored->sha256, 0, 12), "...)\n";

// A script pretending to be an image is refused: the bytes decide, not the name or the browser's Content-Type.
$fake = new UploadedFile((new Psr17Factory())->createStream('<?php echo 1;'), 13, UPLOAD_ERR_OK, 'avatar.png', 'image/png');
try {
    $handler->handle($fake, $storage, 'avatars');
    echo "UNEXPECTED: fake accepted\n";
    exit(1);
} catch (UploadRejectedException $rejected) {
    echo 'rejected: ', $rejected->reason->value, PHP_EOL;
}

$storage->delete($stored->path);
echo "upload example ok\n";
