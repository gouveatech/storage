<?php
declare(strict_types=1);

/**
 * Release homologation of the distributed package. It runs inside a clean Composer consumer (the installed ZIP,
 * no path or VCS repository) and exercises the public API only: Local and S3 drivers, streams, uploads,
 * namespaces, signed URLs, copy/move, multi-page pagination, maxBytes and credential handling.
 * The S3 part needs a real S3-compatible server (GT_S3_ENDPOINT, GT_S3_ACCESS_KEY, GT_S3_SECRET_KEY,
 * GT_S3_BUCKET) and fails instead of skipping when GT_REQUIRE_S3=1.
 * Usage: php release-homologation.php <consumer-directory>
 */

$app = $argv[1] ?? '';
if ($app === '' || !is_file($app . '/vendor/autoload.php')) {
    fwrite(STDERR, "usage: php release-homologation.php <consumer-directory>\n");
    exit(2);
}
require $app . '/vendor/autoload.php';

use GouveaTech\Storage\Exception\ExpiredSignatureException;
use GouveaTech\Storage\Exception\FileAlreadyExistsException;
use GouveaTech\Storage\Exception\FileNotFoundException;
use GouveaTech\Storage\Exception\FileTooLargeException;
use GouveaTech\Storage\Exception\InvalidSignatureException;
use GouveaTech\Storage\Exception\StorageExceptionInterface;
use GouveaTech\Storage\Exception\UnsupportedOperationException;
use GouveaTech\Storage\Exception\UploadRejectedException;
use GouveaTech\Storage\FixedClock;
use GouveaTech\Storage\ListOptions;
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\NamespacedStorage;
use GouveaTech\Storage\S3\S3Config;
use GouveaTech\Storage\S3\S3Credentials;
use GouveaTech\Storage\S3\S3Storage;
use GouveaTech\Storage\SignedUrl\SignedUrlService;
use GouveaTech\Storage\SignedUrl\SigningKeys;
use GouveaTech\Storage\StorageInterface;
use GouveaTech\Storage\Upload\UploadHandler;
use GouveaTech\Storage\Upload\UploadPolicy;
use GouveaTech\Storage\WriteOptions;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\UploadedFile;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

$checks = 0;
function check(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $checks++;
}

/** @param callable(): mixed $action @param class-string<Throwable> $expected */
function refuses(callable $action, string $expected, string $label): void
{
    try {
        $action();
    } catch (Throwable $e) {
        check($e instanceof $expected, $label . ' (got ' . $e::class . ')');

        return;
    }
    check(false, $label . ' (nothing was thrown)');
}

/** Minimal PSR-18 client over curl for the loopback test server; it never follows redirects. */
final class LoopbackCurlClient implements ClientInterface
{
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $handle = curl_init((string) $request->getUri());
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[] = $name . ': ' . implode(', ', $values);
        }
        $headers[] = 'Expect:';
        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $request->getMethod(),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_NOBODY => $request->getMethod() === 'HEAD',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[trim($parts[0])] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        $body = (string) $request->getBody();
        if ($body !== '' || in_array($request->getMethod(), ['PUT', 'POST'], true)) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($handle);
        if ($raw === false) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new RuntimeException('transport failure: ' . $error);
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return new Response($status, $responseHeaders, $request->getMethod() === 'HEAD' ? null : (string) $raw);
    }
}

/**
 * The behaviour every driver (and every namespace view) must share.
 */
function contract(StorageInterface $s, string $label, bool $strictOrderAndNoClobber = true, bool $cursorsAreBound = false): void
{
    // text, binary and empty content round-trip byte-exactly
    $binary = random_bytes(4096) . "\0\xff\r\n";
    $s->write('docs/a.txt', 'alpha');
    $s->write('docs/bin.dat', $binary);
    $s->write('docs/empty.txt', '');
    check($s->read('docs/a.txt') === 'alpha', "{$label}: read text");
    check($s->read('docs/bin.dat') === $binary, "{$label}: binary round trip");
    check($s->read('docs/empty.txt') === '' && $s->size('docs/empty.txt') === 0, "{$label}: empty file");
    check($s->exists('docs/a.txt') && !$s->exists('docs/missing.txt'), "{$label}: exists");

    // overwrite protection
    if ($strictOrderAndNoClobber) {
        refuses(static fn () => $s->write('docs/a.txt', 'beta', new WriteOptions(overwrite: false)), FileAlreadyExistsException::class, "{$label}: no-clobber");
        check($s->read('docs/a.txt') === 'alpha', "{$label}: no-clobber left the original");
    }
    $s->write('docs/a.txt', 'alpha2');
    check($s->read('docs/a.txt') === 'alpha2', "{$label}: overwrite");

    // maxBytes on read, write, copy and move
    refuses(static fn () => $s->read('docs/bin.dat', 100), FileTooLargeException::class, "{$label}: read maxBytes");
    refuses(static fn () => $s->write('docs/big.dat', str_repeat('x', 200), new WriteOptions(maxBytes: 100)), FileTooLargeException::class, "{$label}: write maxBytes");
    check(!$s->exists('docs/big.dat'), "{$label}: oversized write left nothing");
    refuses(static fn () => $s->copy('docs/bin.dat', 'docs/copy-big.dat', new WriteOptions(maxBytes: 100)), FileTooLargeException::class, "{$label}: copy maxBytes");
    check(!$s->exists('docs/copy-big.dat'), "{$label}: oversized copy left nothing");
    refuses(static fn () => $s->move('docs/bin.dat', 'docs/moved-big.dat', new WriteOptions(maxBytes: 100)), FileTooLargeException::class, "{$label}: move maxBytes");
    check($s->exists('docs/bin.dat') && !$s->exists('docs/moved-big.dat'), "{$label}: oversized move kept the source");
    check($s->read('docs/bin.dat') === $binary, "{$label}: source intact after refused move");

    // copy and move
    $s->copy('docs/a.txt', 'docs/b.txt');
    check($s->read('docs/b.txt') === 'alpha2' && $s->exists('docs/a.txt'), "{$label}: copy");
    $s->move('docs/b.txt', 'docs/c.txt');
    check($s->read('docs/c.txt') === 'alpha2' && !$s->exists('docs/b.txt'), "{$label}: move");
    refuses(static fn () => $s->copy('docs/none.txt', 'docs/x.txt'), FileNotFoundException::class, "{$label}: copy of a missing file");
    refuses(static fn () => $s->read('docs/none.txt'), FileNotFoundException::class, "{$label}: read of a missing file");
    if ($strictOrderAndNoClobber) {
        refuses(static fn () => $s->copy('docs/a.txt', 'docs/c.txt', new WriteOptions(overwrite: false)), FileAlreadyExistsException::class, "{$label}: copy no-clobber");
    }
    $s->move('docs/c.txt', 'docs/c.txt');
    check($s->read('docs/c.txt') === 'alpha2', "{$label}: move onto itself keeps the file");

    // streams
    $source = fopen('php://temp', 'w+b');
    fwrite($source, str_repeat('0123456789abcdef', 70000));   // 1.1 MB
    rewind($source);
    $s->writeStream('streams/large.bin', $source);
    fclose($source);
    check($s->size('streams/large.bin') === 1120000, "{$label}: stream upload size");
    $reader = $s->readStream('streams/large.bin');
    $hash = hash_init('sha256');
    $total = 0;
    while (!feof($reader)) {
        $chunk = (string) fread($reader, 65536);
        $total += strlen($chunk);
        hash_update($hash, $chunk);
    }
    fclose($reader);
    check($total === 1120000 && hash_final($hash) === hash('sha256', str_repeat('0123456789abcdef', 70000)), "{$label}: stream download is byte-exact");

    // metadata, mime type and user metadata
    if ($s->capabilities()->userMetadata) {
        $s->write('meta/note.txt', 'hello', new WriteOptions(mimeType: 'text/plain', userMetadata: ['owner' => 'tester']));
        check(($s->metadata('meta/note.txt')->userMetadata['owner'] ?? null) === 'tester', "{$label}: user metadata persisted");
    } else {
        refuses(static fn () => $s->write('meta/note.txt', 'hello', new WriteOptions(userMetadata: ['owner' => 'tester'])), UnsupportedOperationException::class, "{$label}: user metadata refused explicitly");
        check(!$s->exists('meta/note.txt'), "{$label}: refused metadata write left nothing");
        $s->write('meta/note.txt', 'hello');
    }
    check($s->metadata('meta/note.txt')->size === 5 && $s->mimeType('meta/note.txt') !== '', "{$label}: metadata");

    // pagination across several pages: no duplicates, no omissions, ascending order
    for ($i = 0; $i < 25; $i++) {
        $s->write(sprintf('pages/f%02d.txt', $i), (string) $i);
    }
    $seen = [];
    $cursor = null;
    $pages = 0;
    do {
        $page = $s->list('pages', new ListOptions(limit: 7, cursor: $cursor));
        check(count($page->files) <= 7, "{$label}: page limit honoured");
        foreach ($page->files as $file) {
            $seen[] = $file->path->value();
        }
        $cursor = $page->nextCursor;
        $pages++;
        check($pages < 20, "{$label}: pagination terminates");
    } while ($cursor !== null);
    check($pages === 4 && count($seen) === 25 && count(array_unique($seen)) === 25, "{$label}: 25 files over 4 pages without repeats ({$pages} pages, " . count($seen) . ' files)');
    $sorted = $seen;
    sort($sorted, SORT_STRING);
    check($seen === $sorted, "{$label}: listing in ascending byte order");
    $first = $s->list('pages', new ListOptions(limit: 7));
    check($first->nextCursor !== null, "{$label}: first page is truncated");
    // namespaced views bind a cursor to namespace, prefix and options (raw drivers keep their own opaque cursors)
    if ($cursorsAreBound) {
        refuses(static fn () => $s->list('docs', new ListOptions(limit: 7, cursor: $first->nextCursor)), StorageExceptionInterface::class, "{$label}: foreign cursor refused");
        refuses(static fn () => $s->list('pages', new ListOptions(limit: 7, cursor: 'not-a-cursor')), StorageExceptionInterface::class, "{$label}: garbage cursor refused");
    }

    // non-recursive listing reports directories
    $top = $s->list(null, new ListOptions(recursive: false));
    $names = array_map(static fn ($d): string => $d->value(), $top->directories);
    check(in_array('docs', $names, true) && in_array('pages', $names, true), "{$label}: directories at the top level");

    // hostile paths never reach the backend
    foreach (['../escape.txt', 'a/../../b.txt', '/abs.txt', "nul\0.txt", 'a//b.txt'] as $bad) {
        refuses(static fn () => $s->write($bad, 'x'), StorageExceptionInterface::class, "{$label}: hostile path " . json_encode($bad));
    }

    // delete and cleanup
    $s->delete('docs/a.txt');
    check(!$s->exists('docs/a.txt'), "{$label}: delete");
    $s->delete('docs/a.txt');   // idempotent
    check(true, "{$label}: deleting a missing file is idempotent");
    foreach ($s->list(null)->files as $file) {
        $s->delete($file->path);
    }
    check($s->list(null)->files === [], "{$label}: cleanup");
}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-storage-release-' . bin2hex(random_bytes(4));

// ---- Local driver ---------------------------------------------------------------------------------------------
$local = new LocalStorage($tmp . DIRECTORY_SEPARATOR . 'local', createRoot: true);
contract($local, 'local');
check($local->capabilities()->atomicWrites, 'local: atomic writes declared');

// ---- Namespaces over Local ------------------------------------------------------------------------------------
$disk = new LocalStorage($tmp . DIRECTORY_SEPARATOR . 'tenants', createRoot: true);
$acme = NamespacedStorage::forTenant($disk, 'acme');
$globex = NamespacedStorage::forTenant($disk, 'globex');
contract($acme, 'namespace', cursorsAreBound: true);
$acme->write('secret.txt', 'acme only');
for ($i = 0; $i < 12; $i++) {
    $acme->write("p/f{$i}.txt", 'x');
}
check(!$globex->exists('secret.txt') && $globex->list()->files === [], 'namespace: tenant isolation');
refuses(static fn () => $globex->read('secret.txt'), FileNotFoundException::class, 'namespace: other tenant cannot read');
$page = $acme->list('p', new ListOptions(limit: 5));
refuses(static fn () => $globex->list('p', new ListOptions(limit: 5, cursor: $page->nextCursor)), StorageExceptionInterface::class, 'namespace: cursor of another tenant refused');
refuses(static fn () => $acme->list('p', new ListOptions(limit: 6, cursor: $page->nextCursor)), StorageExceptionInterface::class, 'namespace: cursor bound to the page size');
refuses(static fn () => $acme->write('../globex/stolen.txt', 'x'), StorageExceptionInterface::class, 'namespace: traversal out of the tenant');
foreach (array_map(static fn ($d) => $d->value(), $disk->list(null, new ListOptions(recursive: false))->directories) as $d) {
    check(!str_contains($d, '..'), 'namespace: encoded segment has no traversal');
}

// ---- Signed URLs over Local -----------------------------------------------------------------------------------
$clock = new FixedClock(new DateTimeImmutable('2026-12-21T12:00:00Z'));
$signer = new SignedUrlService(new SigningKeys('k1', ['k1' => random_bytes(32)]), $clock);
$a = NamespacedStorage::forTenant($disk, 'acme', $signer, 'https://files.example.test/d');
$g = NamespacedStorage::forTenant($disk, 'globex', $signer, 'https://files.example.test/d');
$a->write('invoice.pdf', 'pdf');
$signed = $a->temporaryUrl('invoice.pdf', $clock->now()->modify('+10 minutes'));
parse_str((string) parse_url($signed->url(), PHP_URL_QUERY), $query);
check($a->verifySignedUrl('invoice.pdf', $query)->value() === 'invoice.pdf', 'signed: valid URL verifies');
refuses(static fn () => $g->verifySignedUrl('invoice.pdf', $query), InvalidSignatureException::class, 'signed: other tenant refused');
refuses(static fn () => $a->verifySignedUrl('other.pdf', $query), InvalidSignatureException::class, 'signed: other path refused');
$tampered = $query;
foreach ($tampered as $k => $v) {
    if (is_string($v) && strlen($v) > 8) {
        $tampered[$k] = substr($v, 0, -1) . ($v[-1] === 'A' ? 'B' : 'A');
        break;
    }
}
refuses(static fn () => $a->verifySignedUrl('invoice.pdf', $tampered), InvalidSignatureException::class, 'signed: tampered query refused');
check(!str_contains((string) $signed, (string) ($query['sig'] ?? $query['signature'] ?? 'no-such-key')) || ($query['sig'] ?? $query['signature'] ?? null) === null, 'signed: string form is redacted');
$clock->set($clock->now()->modify('+11 minutes'));
refuses(static fn () => $a->verifySignedUrl('invoice.pdf', $query), ExpiredSignatureException::class, 'signed: expired URL refused');

// ---- Uploads --------------------------------------------------------------------------------------------------
if (class_exists(finfo::class)) {
    $handler = new UploadHandler(UploadPolicy::images(maxBytes: 1_000_000));
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    $factory = new Psr17Factory();
    $stored = $handler->handle(new UploadedFile($factory->createStream($png), strlen($png), UPLOAD_ERR_OK, '../../evil name.png', 'image/png'), $acme, 'avatars');
    check(str_starts_with($stored->path->value(), 'avatars/') && !str_contains($stored->path->value(), 'evil'), 'upload: stored under a generated name');
    check($acme->read($stored->path) === $png && $stored->sha256 === hash('sha256', $png), 'upload: bytes and hash');
    refuses(static fn () => $handler->handle(new UploadedFile($factory->createStream('<?php echo 1;'), 13, UPLOAD_ERR_OK, 'a.png', 'image/png'), $acme, 'avatars'), UploadRejectedException::class, 'upload: script disguised as image');
    refuses(static fn () => $handler->handle(new UploadedFile($factory->createStream(str_repeat($png, 20000)), strlen($png) * 20000, UPLOAD_ERR_OK, 'a.png', 'image/png'), $acme, 'avatars'), UploadRejectedException::class, 'upload: over the size limit');
    refuses(static fn () => $handler->handle(new UploadedFile($factory->createStream(''), 0, UPLOAD_ERR_NO_FILE, null, null), $acme, 'avatars'), UploadRejectedException::class, 'upload: client error');
} else {
    echo "upload checks skipped: ext-fileinfo is not loaded\n";
}

// ---- Credentials ----------------------------------------------------------------------------------------------
$secret = 'S3cr3t-Value-0123456789-abcdefXYZ';
$token = 'SessionToken-0123456789-abcdef';
$credentials = new S3Credentials('AKIAEXAMPLE', $secret, $token);
foreach ([var_export($credentials, true), print_r($credentials, true), (string) json_encode($credentials)] as $dump) {
    check(!str_contains($dump, $secret) && !str_contains($dump, $token), 'credentials: not exposed by dumps');
}
ob_start();
var_dump($credentials);
$dump = (string) ob_get_clean();
check(!str_contains($dump, $secret) && !str_contains($dump, $token), 'credentials: not exposed by var_dump');
refuses(static fn () => serialize($credentials), Throwable::class, 'credentials: serialization refused');
$config = new S3Config('https://s3.example.test', 'us-east-1', 'bucket-a', $credentials);
check(!str_contains(var_export($config, true), $secret) && !str_contains(print_r($config, true), $token), 'credentials: not exposed through the config');

// ---- S3 (real server) -----------------------------------------------------------------------------------------
$endpoint = getenv('GT_S3_ENDPOINT');
$require = getenv('GT_REQUIRE_S3') === '1';
if ($endpoint === false || $endpoint === '') {
    if ($require) {
        check(false, 's3: GT_REQUIRE_S3=1 but no GT_S3_ENDPOINT is configured');
    }
    echo "s3 homologation skipped: no GT_S3_ENDPOINT (local run)\n";
} else {
    $scheme = (string) (parse_url($endpoint, PHP_URL_SCHEME) ?: 'https');
    $factory = new Psr17Factory();
    $prefix = 'release-' . bin2hex(random_bytes(4)) . '/';
    $s3Credentials = new S3Credentials((string) getenv('GT_S3_ACCESS_KEY'), (string) getenv('GT_S3_SECRET_KEY'));
    $s3Config = new S3Config($endpoint, getenv('GT_S3_REGION') ?: 'us-east-1', (string) getenv('GT_S3_BUCKET'), $s3Credentials, allowInsecureHttp: $scheme === 'http', keyPrefix: $prefix);
    $http = new LoopbackCurlClient();
    $s3 = new S3Storage($s3Config, $http, $factory, $factory);
    contract($s3, 's3', strictOrderAndNoClobber: false);

    // two tenants on one bucket
    $t1 = NamespacedStorage::forTenant($s3, 'acme');
    $t2 = NamespacedStorage::forTenant($s3, 'globex');
    contract($t1, 's3-namespace', strictOrderAndNoClobber: false, cursorsAreBound: true);
    $t1->write('only.txt', 'acme');
    check(!$t2->exists('only.txt') && $t2->list()->files === [], 's3-namespace: tenant isolation');
    for ($i = 0; $i < 12; $i++) {
        $t1->write("p/f{$i}.txt", 'x');
    }
    $page = $t1->list('p', new ListOptions(limit: 5));
    refuses(static fn () => $t2->list('p', new ListOptions(limit: 5, cursor: $page->nextCursor)), StorageExceptionInterface::class, 's3-namespace: cursor of another tenant refused');
    foreach ($t1->list()->files as $file) {
        $t1->delete($file->path);
    }

    // a prefix-confined driver sees nothing of the rest of the bucket
    $other = new S3Storage(new S3Config($endpoint, getenv('GT_S3_REGION') ?: 'us-east-1', (string) getenv('GT_S3_BUCKET'), $s3Credentials, allowInsecureHttp: $scheme === 'http', keyPrefix: 'other-' . bin2hex(random_bytes(3)) . '/'), $http, $factory, $factory);
    $s3->write('confined.txt', 'inside');
    check(!$other->exists('confined.txt'), 's3: key prefix confines the driver');

    // pre-signed URLs are honoured by the server, and tampering or a wrong key is refused
    $s3->write('signed.txt', 'signed body');
    $url = $s3->temporaryUrl('signed.txt', (new DateTimeImmutable())->modify('+5 minutes'))->url();
    $response = $http->sendRequest($factory->createRequest('GET', $url));
    check($response->getStatusCode() === 200 && (string) $response->getBody() === 'signed body', 's3: pre-signed URL fetches the object');
    $bad = $http->sendRequest($factory->createRequest('GET', $url . '0'));
    check($bad->getStatusCode() >= 400, 's3: tampered pre-signed URL refused by the server');
    $wrong = new S3Storage(new S3Config($endpoint, getenv('GT_S3_REGION') ?: 'us-east-1', (string) getenv('GT_S3_BUCKET'), new S3Credentials((string) getenv('GT_S3_ACCESS_KEY'), 'wrong-secret-0123456789'), allowInsecureHttp: $scheme === 'http', keyPrefix: $prefix), $http, $factory, $factory);
    refuses(static fn () => $wrong->read('signed.txt'), StorageExceptionInterface::class, 's3: wrong credentials refused');
    try {
        $wrong->read('signed.txt');
    } catch (StorageExceptionInterface $e) {
        check(!str_contains($e->getMessage(), 'wrong-secret-0123456789'), 's3: the secret is not in the error message');
    }
    $s3->delete('signed.txt');
    $s3->delete('confined.txt');

    // a multi-page listing larger than one S3 page (1000 keys is the server maximum per request)
    $many = 'many/';
    for ($i = 0; $i < 60; $i++) {
        $s3->write(sprintf('%sk%03d', $many, $i), (string) $i);
    }
    $seen = [];
    $cursor = null;
    $pages = 0;
    do {
        $page = $s3->list('many', new ListOptions(limit: 25, cursor: $cursor));
        foreach ($page->files as $file) {
            $seen[] = $file->path->value();
        }
        $cursor = $page->nextCursor;
        $pages++;
    } while ($cursor !== null && $pages < 10);
    check($pages === 3 && count($seen) === 60 && count(array_unique($seen)) === 60, "s3: 60 keys over 3 pages ({$pages} pages, " . count($seen) . ' keys)');
    foreach ($seen as $key) {
        $s3->delete($key);
    }

    // multipart upload (above the part size) through writeStream
    $partSize = S3Config::MIN_PART_SIZE;
    $multipart = new S3Storage(new S3Config($endpoint, getenv('GT_S3_REGION') ?: 'us-east-1', (string) getenv('GT_S3_BUCKET'), $s3Credentials, allowInsecureHttp: $scheme === 'http', partSize: $partSize, keyPrefix: $prefix), $http, $factory, $factory);
    $stream = fopen('php://temp', 'w+b');
    $chunk = random_bytes(1024 * 1024);
    $hash = hash_init('sha256');
    for ($i = 0; $i < 11; $i++) {   // 11 MiB: three parts
        fwrite($stream, $chunk);
        hash_update($hash, $chunk);
    }
    rewind($stream);
    $multipart->writeStream('multipart.bin', $stream);
    fclose($stream);
    check($multipart->size('multipart.bin') === 11 * 1024 * 1024, 's3: multipart size');
    $reader = $multipart->readStream('multipart.bin');
    $check = hash_init('sha256');
    while (!feof($reader)) {
        hash_update($check, (string) fread($reader, 65536));
    }
    fclose($reader);
    check(hash_final($check) === hash_final($hash), 's3: multipart round trip is byte-exact');
    $multipart->delete('multipart.bin');
}

// ---- cleanup --------------------------------------------------------------------------------------------------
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
if (is_dir($tmp)) {
    $remove($tmp);
}

echo "release homologation passed ({$checks} checks)\n";
