<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Integration;

use GouveaTech\Storage\Exception\AccessDeniedException;
use GouveaTech\Storage\Exception\FileAlreadyExistsException;
use GouveaTech\Storage\Exception\FileNotFoundException;
use GouveaTech\Storage\Exception\FileTooLargeException;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\ListOptions;
use GouveaTech\Storage\NamespacedStorage;
use GouveaTech\Storage\S3\S3Storage;
use GouveaTech\Storage\SignedOperation;
use GouveaTech\Storage\SystemClock;
use GouveaTech\Storage\Tests\Support\S3Env;
use GouveaTech\Storage\WriteOptions;
use PHPUnit\Framework\TestCase;

/** Runs against a real S3-compatible server (SeaweedFS in CI). */
final class S3StorageIntegrationTest extends TestCase
{
    private S3Storage $s3;
    private string $prefix;

    protected function setUp(): void
    {
        S3Env::requireOrSkip();
        $this->prefix = S3Env::uniquePrefix();
        $this->s3 = S3Env::storage($this->prefix);
    }

    protected function tearDown(): void
    {
        if (!S3Env::enabled()) {
            return;
        }
        foreach ($this->s3->list()->files as $file) {
            $this->s3->delete($file->path);
        }
    }

    public function testRoundTripBinaryEmptyAndUnicodeKeys(): void
    {
        $binary = implode('', array_map('chr', range(0, 255)));
        $this->s3->write('bin/all.bytes', $binary);
        $this->s3->write('empty.txt', '');
        $this->s3->write('Ünï/çödé ✓ & more+plus.txt', 'unicode');

        self::assertSame($binary, $this->s3->read('bin/all.bytes'));
        self::assertSame('', $this->s3->read('empty.txt'));
        self::assertSame('unicode', $this->s3->read('Ünï/çödé ✓ & more+plus.txt'));
        self::assertSame(256, $this->s3->size('bin/all.bytes'));
        self::assertTrue($this->s3->exists('empty.txt'));
        self::assertFalse($this->s3->exists('missing.txt'));
    }

    public function testMissingObjectIsNotFoundAndBadCredentialsAreAccessDenied(): void
    {
        try {
            $this->s3->read('missing.txt');
            self::fail('expected FileNotFoundException');
        } catch (FileNotFoundException) {
        }
        $bad = S3Env::storage($this->prefix, secret: 'definitely-the-wrong-secret-key');
        $this->expectException(AccessDeniedException::class);
        $bad->read('anything.txt');
    }

    public function testMetadataMimeAndUserMetadata(): void
    {
        $this->s3->write('doc.json', '{"a":1}', new WriteOptions(mimeType: 'application/json', userMetadata: ['owner' => 'tenant-a', 'kind' => 'report']));
        $meta = $this->s3->metadata('doc.json');
        self::assertSame(7, $meta->size);
        self::assertSame('application/json', $meta->mimeType);
        self::assertSame(['kind' => 'report', 'owner' => 'tenant-a'], $meta->userMetadata);
        self::assertNotNull($meta->etag);
        self::assertSame('application/json', $this->s3->mimeType('doc.json'));
    }

    public function testCopyMoveAndDelete(): void
    {
        $this->s3->write('a.txt', 'payload', new WriteOptions(mimeType: 'text/plain'));
        $this->s3->copy('a.txt', 'dir/b.txt');
        $this->s3->move('a.txt', 'dir/c.txt');
        self::assertSame('payload', $this->s3->read('dir/b.txt'));
        self::assertSame('payload', $this->s3->read('dir/c.txt'));
        self::assertFalse($this->s3->exists('a.txt'));
        $this->s3->delete('dir/b.txt');
        $this->s3->delete('dir/b.txt');
        self::assertFalse($this->s3->exists('dir/b.txt'));
        $this->expectException(FileNotFoundException::class);
        $this->s3->copy('nothing.txt', 'x.txt');
    }

    public function testCopyAndMoveEnforceMaxBytesAgainstTheSourceObject(): void
    {
        $this->s3->write('bounded-source.txt', 'payload');

        try {
            $this->s3->copy('bounded-source.txt', 'copy-too-large.txt', new WriteOptions(maxBytes: 6));
            self::fail('expected FileTooLargeException');
        } catch (FileTooLargeException) {
        }
        self::assertFalse($this->s3->exists('copy-too-large.txt'));

        try {
            $this->s3->move('bounded-source.txt', 'move-too-large.txt', new WriteOptions(maxBytes: 6));
            self::fail('expected FileTooLargeException');
        } catch (FileTooLargeException) {
        }
        self::assertTrue($this->s3->exists('bounded-source.txt'));
        self::assertFalse($this->s3->exists('move-too-large.txt'));

        $this->s3->copy('bounded-source.txt', 'copy-bounded.txt', new WriteOptions(maxBytes: 7));
        self::assertSame('payload', $this->s3->read('copy-bounded.txt'));
        $this->s3->move('bounded-source.txt', 'move-bounded.txt', new WriteOptions(maxBytes: 7));
        self::assertFalse($this->s3->exists('bounded-source.txt'));
        self::assertSame('payload', $this->s3->read('move-bounded.txt'));
    }

    public function testTenantNamespacesPaginateOpaqueS3CursorsAndRejectReuse(): void
    {
        $a = NamespacedStorage::forTenant($this->s3, 'cursor-tenant-a');
        $b = NamespacedStorage::forTenant($this->s3, 'cursor-tenant-b');
        $names = ['a.txt', 'b.txt', 'c.txt', 'd.txt', 'e.txt'];
        foreach ($names as $name) {
            $a->write($name, $name);
        }
        $b->write('private.txt', 'tenant-b');

        $page = $a->list(null, new ListOptions(limit: 2));
        self::assertNotNull($page->nextCursor);
        foreach ([
            static fn () => $b->list(null, new ListOptions(limit: 2, cursor: $page->nextCursor)),
            static fn () => $a->list('nested', new ListOptions(limit: 2, cursor: $page->nextCursor)),
            static fn () => $a->list(null, new ListOptions(limit: 3, cursor: $page->nextCursor)),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('a cursor was reused across a tenant or list filter');
            } catch (InvalidConfigurationException) {
            }
        }

        $seen = array_map(static fn ($file): string => $file->path->value(), $page->files);
        $cursor = $page->nextCursor;
        $pages = 1;
        while ($cursor !== null && $pages < 10) {
            $page = $a->list(null, new ListOptions(limit: 2, cursor: $cursor));
            foreach ($page->files as $file) {
                $seen[] = $file->path->value();
            }
            $cursor = $page->nextCursor;
            $pages++;
        }

        self::assertSame($names, $seen);
        self::assertSame(3, $pages);
        self::assertSame(['private.txt'], array_map(static fn ($file): string => $file->path->value(), $b->list()->files));
    }

    public function testNoClobberWithoutConditionalWritesUsesPreflightAndIsReportedAsNonAtomic(): void
    {
        self::assertFalse($this->s3->capabilities()->noClobberWrites);
        $this->s3->write('once.txt', 'first');
        try {
            $this->s3->write('once.txt', 'second', new WriteOptions(overwrite: false));
            self::fail('expected FileAlreadyExistsException');
        } catch (FileAlreadyExistsException) {
        }
        self::assertSame('first', $this->s3->read('once.txt'));
    }

    public function testListingIsPaginatedSortedAndPrefixScoped(): void
    {
        $names = ['b.txt', 'a.txt', 'dir/z.txt', 'dir/y.txt', 'c/d.txt', 'a-b.txt', 'sp ace.txt'];
        foreach ($names as $name) {
            $this->s3->write($name, 'x');
        }
        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->s3->list(null, new ListOptions(limit: 3, cursor: $cursor));
            foreach ($page->files as $file) {
                $seen[] = $file->path->value();
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < 20);
        $expected = $names;
        sort($expected, SORT_STRING);
        self::assertSame($expected, $seen);
        self::assertSame(3, $pages);

        $flat = $this->s3->list(null, new ListOptions(recursive: false));
        self::assertSame(['a-b.txt', 'a.txt', 'b.txt', 'sp ace.txt'], array_map(static fn ($f): string => $f->path->value(), $flat->files));
        self::assertSame(['c', 'dir'], array_map(static fn ($d): string => $d->value(), $flat->directories));
        self::assertCount(2, $this->s3->list('dir')->files);
    }

    public function testStreamRoundTripAndMultipartUploadOfLargeObject(): void
    {
        $size = 12 * 1024 * 1024 + 123;
        $source = fopen('php://temp', 'w+b');
        self::assertIsResource($source);
        $hash = hash_init('sha256');
        $remaining = $size;
        while ($remaining > 0) {
            $chunk = random_bytes(min(1048576, $remaining));
            fwrite($source, $chunk);
            hash_update($hash, $chunk);
            $remaining -= strlen($chunk);
        }
        rewind($source);
        $before = memory_get_peak_usage(true);
        $this->s3->writeStream('big/object.bin', $source, new WriteOptions(mimeType: 'application/octet-stream'));
        fclose($source);

        self::assertSame($size, $this->s3->size('big/object.bin'));
        $stream = $this->s3->readStream('big/object.bin');
        $check = hash_init('sha256');
        while (!feof($stream)) {
            hash_update($check, (string) fread($stream, 65536));
        }
        fclose($stream);
        self::assertSame(hash_final($hash), hash_final($check));
        self::assertLessThan(64 * 1024 * 1024, memory_get_peak_usage(true) - $before);
        self::assertSame([], $this->incompleteUploads());
    }

    public function testFailedMultipartUploadIsAbortedAndLeavesNothing(): void
    {
        $failing = fopen('php://temp', 'w+b');
        self::assertIsResource($failing);
        fwrite($failing, str_repeat('z', 11 * 1024 * 1024));
        rewind($failing);
        try {
            $this->s3->writeStream('limited/object.bin', $failing, new WriteOptions(maxBytes: 8 * 1024 * 1024 + 10));
            self::fail('expected FileTooLargeException');
        } catch (FileTooLargeException) {
        }
        fclose($failing);
        self::assertFalse($this->s3->exists('limited/object.bin'));
        self::assertSame([], $this->incompleteUploads());
    }

    public function testReadHonoursLimits(): void
    {
        $this->s3->write('r.bin', str_repeat('a', 2000));
        $this->expectException(FileTooLargeException::class);
        $this->s3->read('r.bin', 1000);
    }

    public function testPresignedUrlsWorkAndRejectTampering(): void
    {
        $this->s3->write('shared.txt', 'visible');
        $url = $this->s3->temporaryUrl('shared.txt', (new SystemClock())->now()->modify('+5 minutes'))->url();
        self::assertSame('visible', $this->fetch('GET', $url)['body']);
        self::assertSame(403, $this->fetch('GET', $url . '0')['status']);
        self::assertSame(403, $this->fetch('GET', str_replace('shared.txt', 'other.txt', $url))['status']);
        self::assertSame(403, $this->fetch('PUT', $url, 'overwrite')['status']);

        $put = $this->s3->temporaryUrl('uploaded.txt', (new SystemClock())->now()->modify('+5 minutes'), SignedOperation::Write)->url();
        self::assertContains($this->fetch('PUT', $put, 'via url')['status'], [200, 201, 204]);
        self::assertSame('via url', $this->s3->read('uploaded.txt'));
    }

    public function testPresignedUrlsDoNotLeakInStringForm(): void
    {
        $signed = $this->s3->temporaryUrl('shared.txt', (new SystemClock())->now()->modify('+5 minutes'));
        self::assertStringNotContainsString('X-Amz-Signature', (string) $signed);
        self::assertStringNotContainsString('X-Amz-Signature', print_r($signed, true));
    }

    public function testExpiredPresignedUrlIsRejectedByTheServer(): void
    {
        $this->s3->write('short.txt', 'x');
        $past = new class () implements \GouveaTech\Storage\Clock {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('-2 hours');
            }
        };
        $factory = new \Nyholm\Psr7\Factory\Psr17Factory();
        $old = new S3Storage(S3Env::config($this->prefix), S3Env::client(), $factory, $factory, $past);
        $url = $old->temporaryUrl('short.txt', (new \DateTimeImmutable('-2 hours'))->modify('+60 seconds'))->url();
        self::assertSame(403, $this->fetch('GET', $url)['status']);
    }

    public function testTenantNamespacesAreIsolatedOverS3(): void
    {
        $a = NamespacedStorage::forTenant($this->s3, 'tenant-a');
        $b = NamespacedStorage::forTenant($this->s3, 'tenant-b');
        $a->write('secret.txt', 'A');
        self::assertFalse($b->exists('secret.txt'));
        self::assertSame([], $b->list()->files);
        $b->delete('secret.txt');
        self::assertSame('A', $a->read('secret.txt'));
        self::assertSame(['secret.txt'], array_map(static fn ($f): string => $f->path->value(), $a->list()->files));
    }

    public function testKeyPrefixConfinesTheDriver(): void
    {
        $other = S3Env::storage(S3Env::uniquePrefix());
        $this->s3->write('mine.txt', 'x');
        self::assertFalse($other->exists('mine.txt'));
        self::assertSame([], $other->list()->files);
    }

    /** @return list<string> */
    private function incompleteUploads(): array
    {
        $factory = new \Nyholm\Psr7\Factory\Psr17Factory();
        $config = S3Env::config($this->prefix);
        $signer = new \GouveaTech\Storage\S3\SigV4Signer($config->credentials, $config->region);
        $query = ['uploads' => '', 'prefix' => $this->prefix];
        $headers = $signer->signRequest('GET', $config->objectPath(''), $query, ['host' => $config->authority()], \GouveaTech\Storage\S3\SigV4Signer::EMPTY_PAYLOAD_HASH, new \DateTimeImmutable());
        $request = $factory->createRequest('GET', $config->baseUrl() . $config->objectPath('') . '?' . \GouveaTech\Storage\S3\SigV4Signer::canonicalQuery($query));
        foreach ($headers as $name => $value) {
            if ($name !== 'host') {
                $request = $request->withHeader($name, $value);
            }
        }
        $response = S3Env::client()->sendRequest($request);
        self::assertSame(200, $response->getStatusCode());
        $xml = simplexml_load_string((string) $response->getBody());
        self::assertNotFalse($xml);
        $uploads = [];
        foreach ($xml->xpath('//*[local-name()="Upload"]/*[local-name()="Key"]') ?: [] as $key) {
            $uploads[] = (string) $key;
        }

        return $uploads;
    }

    /** @return array{status: int, body: string} */
    private function fetch(string $method, string $url, string $body = ''): array
    {
        $factory = new \Nyholm\Psr7\Factory\Psr17Factory();
        $request = $factory->createRequest($method, $url);
        if ($body !== '') {
            $request = $request->withBody($factory->createStream($body));
        }
        $response = S3Env::client()->sendRequest($request);

        return ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
    }
}
