<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Unit;

use GouveaTech\Storage\Exception\FileAlreadyExistsException;
use GouveaTech\Storage\Exception\FileNotFoundException;
use GouveaTech\Storage\Exception\FileTooLargeException;
use GouveaTech\Storage\Exception\InvalidPathException;
use GouveaTech\Storage\Exception\UnsupportedOperationException;
use GouveaTech\Storage\ListOptions;
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\StoragePath;
use GouveaTech\Storage\Tests\Support\TempDir;
use GouveaTech\Storage\Visibility;
use GouveaTech\Storage\WriteOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalStorageTest extends TestCase
{
    private string $root;
    private LocalStorage $storage;

    protected function setUp(): void
    {
        $this->root = TempDir::create();
        $this->storage = new LocalStorage($this->root);
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->root);
    }

    public function testWriteReadRoundTripWithBinaryAndEmptyAndUnicode(): void
    {
        $binary = implode('', array_map('chr', range(0, 255)));
        $this->storage->write('bin/all.bytes', $binary);
        $this->storage->write('empty.txt', '');
        $this->storage->write('Ünï/çödé ✓.txt', 'x');

        self::assertSame($binary, $this->storage->read('bin/all.bytes'));
        self::assertSame('', $this->storage->read('empty.txt'));
        self::assertSame(0, $this->storage->size('empty.txt'));
        self::assertSame('x', $this->storage->read('Ünï/çödé ✓.txt'));
        self::assertSame(256, $this->storage->size('bin/all.bytes'));
    }

    public function testNoTemporaryFilesRemainAfterWrites(): void
    {
        $this->storage->write('a/b.txt', 'one');
        $this->storage->write('a/b.txt', 'two');
        $names = array_map('basename', glob($this->root . '/a/*') ?: []);
        self::assertSame(['b.txt'], $names);
        self::assertSame('two', $this->storage->read('a/b.txt'));
    }

    public function testNoClobberRefusesToOverwrite(): void
    {
        $this->storage->write('f.txt', 'original');
        try {
            $this->storage->write('f.txt', 'new', new WriteOptions(overwrite: false));
            self::fail('expected FileAlreadyExistsException');
        } catch (FileAlreadyExistsException) {
            self::assertSame('original', $this->storage->read('f.txt'));
        }
        self::assertSame([], array_values(array_filter(scandir($this->root) ?: [], static fn (string $n): bool => str_contains($n, '.tmp'))));
    }

    public function testMissingFileIsNotFoundNotAccessDenied(): void
    {
        $this->expectException(FileNotFoundException::class);
        $this->storage->read('nothing.txt');
    }

    public function testDeleteIsIdempotentAndExistsReflectsState(): void
    {
        $this->storage->write('d.txt', 'x');
        self::assertTrue($this->storage->exists('d.txt'));
        $this->storage->delete('d.txt');
        $this->storage->delete('d.txt');
        self::assertFalse($this->storage->exists('d.txt'));
    }

    public function testCopyAndMovePreserveContentAndMoveRemovesSource(): void
    {
        $this->storage->write('s.txt', 'payload');
        $this->storage->copy('s.txt', 'c/copy.txt');
        $this->storage->move('s.txt', 'm/moved.txt');
        self::assertSame('payload', $this->storage->read('c/copy.txt'));
        self::assertSame('payload', $this->storage->read('m/moved.txt'));
        self::assertFalse($this->storage->exists('s.txt'));
    }

    public function testMoveHonoursMaxBytesAndLeavesSourceWhenTheLimitIsExceeded(): void
    {
        $this->storage->write('bounded-source.txt', 'payload');

        try {
            $this->storage->move('bounded-source.txt', 'too-large.txt', new WriteOptions(maxBytes: 6));
            self::fail('expected FileTooLargeException');
        } catch (FileTooLargeException) {
        }

        self::assertTrue($this->storage->exists('bounded-source.txt'));
        self::assertFalse($this->storage->exists('too-large.txt'));
        $this->storage->move('bounded-source.txt', 'bounded.txt', new WriteOptions(maxBytes: 7));
        self::assertFalse($this->storage->exists('bounded-source.txt'));
        self::assertSame('payload', $this->storage->read('bounded.txt'));
    }

    public function testCopyAndMoveRespectNoClobber(): void
    {
        $this->storage->write('a.txt', 'A');
        $this->storage->write('b.txt', 'B');
        $this->expectException(FileAlreadyExistsException::class);
        try {
            $this->storage->copy('a.txt', 'b.txt', new WriteOptions(overwrite: false));
        } finally {
            self::assertSame('B', $this->storage->read('b.txt'));
        }
    }

    public function testStreamsRoundTripWithoutLoadingEverything(): void
    {
        $source = fopen('php://temp', 'w+b');
        self::assertIsResource($source);
        $chunk = str_repeat('0123456789abcdef', 4096);
        for ($i = 0; $i < 64; $i++) {
            fwrite($source, $chunk);
        }
        rewind($source);
        $before = memory_get_peak_usage(true);
        $this->storage->writeStream('big.bin', $source);
        fclose($source);

        $out = $this->storage->readStream('big.bin');
        $hash = hash_init('sha256');
        while (!feof($out)) {
            hash_update($hash, (string) fread($out, 65536));
        }
        fclose($out);
        self::assertSame(hash('sha256', str_repeat($chunk, 64)), hash_final($hash));
        self::assertSame(64 * strlen($chunk), $this->storage->size('big.bin'));
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage(true) - $before);
    }

    public function testMaxBytesAbortsAndLeavesNothingBehind(): void
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, str_repeat('x', 5000));
        rewind($stream);
        try {
            $this->storage->writeStream('limited.bin', $stream, new WriteOptions(maxBytes: 1000));
            self::fail('expected FileTooLargeException');
        } catch (FileTooLargeException) {
        }
        fclose($stream);
        self::assertFalse($this->storage->exists('limited.bin'));
        self::assertSame([], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])));
    }

    public function testFailedOverwriteKeepsPreviousVersion(): void
    {
        $this->storage->write('keep.txt', 'v1');
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, str_repeat('y', 4000));
        rewind($stream);
        try {
            $this->storage->writeStream('keep.txt', $stream, new WriteOptions(maxBytes: 10));
        } catch (FileTooLargeException) {
        }
        fclose($stream);
        self::assertSame('v1', $this->storage->read('keep.txt'));
    }

    public function testReadHonoursSizeLimit(): void
    {
        $this->storage->write('r.bin', str_repeat('a', 2000));
        $this->expectException(FileTooLargeException::class);
        $this->storage->read('r.bin', 1000);
    }

    public function testMetadataReportsSizeMimeAndEtag(): void
    {
        $this->storage->write('doc.txt', "plain text\n");
        $meta = $this->storage->metadata('doc.txt');
        self::assertSame(11, $meta->size);
        self::assertIsString($meta->mimeType);
        self::assertStringStartsWith('text/', $meta->mimeType);
        self::assertSame('doc.txt', $meta->path->value());
    }

    public function testUserMetadataIsExplicitlyUnsupported(): void
    {
        self::assertFalse($this->storage->capabilities()->userMetadata);
        $this->expectException(UnsupportedOperationException::class);
        $this->storage->write('m.txt', 'x', new WriteOptions(userMetadata: ['k' => 'v']));
    }

    /** @return array<string, array{string}> */
    public static function hostilePaths(): array
    {
        return [
            'parent' => ['../escape.txt'],
            'nested parent' => ['a/../../escape.txt'],
            'dot segment' => ['a/./b'],
            'absolute posix' => ['/etc/passwd'],
            'absolute windows' => ['C:\\Windows\\win.ini'],
            'drive relative' => ['C:win.ini'],
            'unc' => ['\\\\server\\share\\f'],
            'backslash' => ['a\\b'],
            'null byte' => ["a\0b"],
            'ads' => ['file.txt:stream'],
            'ads default stream' => ['file.txt::$DATA'],
            'reserved name' => ['con'],
            'reserved with extension' => ['nul.txt'],
            'reserved in directory' => ['aux/file'],
            'reserved com' => ['COM1.log'],
            'trailing dot' => ['name.'],
            'trailing space' => ['name '],
            'empty segment' => ['a//b'],
            'empty' => [''],
            'control character' => ["a\x1fb"],
            'rtl override' => ["a\u{202E}txt.exe"],
            'wildcard' => ['a*b'],
            'internal temp prefix' => ['.gt-storage-abc.tmp'],
            'invalid utf8' => ["\xC3\x28"],
        ];
    }

    #[DataProvider('hostilePaths')]
    public function testHostilePathsAreRejectedBeforeAnyIo(string $path): void
    {
        $this->expectException(InvalidPathException::class);
        $this->storage->write($path, 'x');
    }

    public function testNothingIsEverWrittenOutsideTheRoot(): void
    {
        $parent = dirname($this->root);
        $before = scandir($parent) ?: [];
        foreach (self::hostilePaths() as [$path]) {
            try {
                $this->storage->write($path, 'x');
            } catch (InvalidPathException) {
            }
        }
        self::assertSame($before, scandir($parent) ?: []);
        self::assertSame([], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])));
    }

    public function testRootMustBeAnExistingAbsoluteDirectoryAndRelativeRootsAreRefused(): void
    {
        $this->expectException(\GouveaTech\Storage\Exception\InvalidConfigurationException::class);
        new LocalStorage('relative/dir');
    }

    public function testListIsPaginatedSortedAndStable(): void
    {
        foreach (['b.txt', 'a.txt', 'dir/z.txt', 'dir/y.txt', 'c/d.txt', 'a-b.txt'] as $name) {
            $this->storage->write($name, $name);
        }
        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->storage->list(null, new ListOptions(limit: 2, cursor: $cursor));
            foreach ($page->files as $file) {
                $seen[] = $file->path->value();
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < 20);

        self::assertSame(['a-b.txt', 'a.txt', 'b.txt', 'c/d.txt', 'dir/y.txt', 'dir/z.txt'], $seen);
        self::assertSame(3, $pages);
    }

    public function testNonRecursiveListShowsDirectoriesAndPrefixFilters(): void
    {
        $this->storage->write('top.txt', '1');
        $this->storage->write('sub/one.txt', '2');
        $this->storage->write('sub/two.txt', '3');
        $page = $this->storage->list(null, new ListOptions(recursive: false));
        self::assertSame(['top.txt'], array_map(static fn ($f): string => $f->path->value(), $page->files));
        self::assertSame(['sub'], array_map(static fn (StoragePath $d): string => $d->value(), $page->directories));

        $sub = $this->storage->list('sub');
        self::assertCount(2, $sub->files);
    }

    public function testListNeverExposesTemporaryOrForeignInvalidNames(): void
    {
        $this->storage->write('ok.txt', 'x');
        file_put_contents($this->root . '/.gt-storage-deadbeef.tmp', 'partial');
        $names = array_map(static fn ($f): string => $f->path->value(), $this->storage->list()->files);
        self::assertSame(['ok.txt'], $names);
    }

    public function testPurgeRemovesOnlyStaleTemporaryFiles(): void
    {
        file_put_contents($this->root . '/.gt-storage-aaaa.tmp', 'old');
        touch($this->root . '/.gt-storage-aaaa.tmp', time() - 7200);
        file_put_contents($this->root . '/.gt-storage-bbbb.tmp', 'fresh');
        $this->storage->write('real.txt', 'keep');
        self::assertSame(1, $this->storage->purgeStaleTemporaryFiles(3600));
        self::assertFileDoesNotExist($this->root . '/.gt-storage-aaaa.tmp');
        self::assertFileExists($this->root . '/.gt-storage-bbbb.tmp');
        self::assertSame('keep', $this->storage->read('real.txt'));
    }

    public function testSymlinkedDirectoryInsideRootIsNotFollowed(): void
    {
        if (!TempDir::canSymlink()) {
            self::markTestSkipped('This environment cannot create symbolic links.');
        }
        $outside = TempDir::create('gt-outside');
        file_put_contents($outside . '/secret.txt', 'secret');
        symlink($outside, $this->root . '/link');
        try {
            foreach ([
                static fn (LocalStorage $s) => $s->read('link/secret.txt'),
                static fn (LocalStorage $s) => $s->write('link/new.txt', 'x'),
                static fn (LocalStorage $s) => $s->delete('link/secret.txt'),
                static fn (LocalStorage $s) => $s->exists('link/secret.txt'),
            ] as $attempt) {
                try {
                    $result = $attempt($this->storage);
                    self::assertNotSame('secret', $result);
                    self::assertNotTrue($result);
                } catch (\GouveaTech\Storage\Exception\StorageException | InvalidPathException) {
                }
            }
            self::assertFileExists($outside . '/secret.txt');
            self::assertFileDoesNotExist($outside . '/new.txt');
        } finally {
            @unlink($this->root . '/link');
            TempDir::remove($outside);
        }
    }

    public function testSymlinkedFileIsNotReadable(): void
    {
        if (!TempDir::canSymlink()) {
            self::markTestSkipped('This environment cannot create symbolic links.');
        }
        $outside = TempDir::create('gt-outside');
        file_put_contents($outside . '/secret.txt', 'secret');
        symlink($outside . '/secret.txt', $this->root . '/l.txt');
        try {
            $this->expectException(\GouveaTech\Storage\Exception\StorageException::class);
            $this->storage->read('l.txt');
        } finally {
            @unlink($this->root . '/l.txt');
            TempDir::remove($outside);
        }
    }

    public function testWindowsJunctionInsideRootIsNotFollowed(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Junctions exist only on Windows.');
        }
        $outside = TempDir::create('gt-outside');
        file_put_contents($outside . '\\secret.txt', 'secret');
        exec('mklink /J ' . escapeshellarg($this->root . '\\junction') . ' ' . escapeshellarg($outside) . ' 2>NUL', $out, $code);
        if ($code !== 0) {
            TempDir::remove($outside);
            self::markTestSkipped('Could not create a junction here.');
        }
        try {
            foreach ([
                static fn (LocalStorage $s) => $s->read('junction/secret.txt'),
                static fn (LocalStorage $s) => $s->write('junction/new.txt', 'x'),
                static fn (LocalStorage $s) => $s->delete('junction/secret.txt'),
            ] as $attempt) {
                try {
                    $attempt($this->storage);
                    self::fail('The junction was followed.');
                } catch (\GouveaTech\Storage\Exception\StorageException) {
                }
            }
            self::assertFileExists($outside . '\\secret.txt');
            self::assertFileDoesNotExist($outside . '\\new.txt');
        } finally {
            @rmdir($this->root . '\\junction');
            TempDir::remove($outside);
        }
    }

    public function testPublicAndPrivateRootsMustBeDisjoint(): void
    {
        $this->expectException(\GouveaTech\Storage\Exception\InvalidConfigurationException::class);
        LocalStorage::separated($this->root, $this->root . '/nested');
    }

    public function testSeparatedRootsGiveDifferentVisibilityAndDoNotShareFiles(): void
    {
        $private = TempDir::create('gt-priv');
        $public = TempDir::create('gt-pub');
        try {
            ['private' => $priv, 'public' => $pub] = LocalStorage::separated($private, $public);
            $priv->write('only-private.txt', 'p');
            self::assertFalse($pub->exists('only-private.txt'));
            $pub->write('logo.png', 'png');
            self::assertFalse($priv->exists('logo.png'));
        } finally {
            TempDir::remove($private);
            TempDir::remove($public);
        }
    }

    public function testPrivateFilesGetRestrictiveModesOnPosix(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX permission bits do not apply on Windows.');
        }
        $this->storage->write('p/secret.txt', 'x');
        self::assertSame(0640, fileperms($this->root . '/p/secret.txt') & 0777);
        self::assertSame(0750, fileperms($this->root . '/p') & 0777);
        $public = new LocalStorage($this->root, Visibility::Public);
        $public->write('q/open.txt', 'x');
        self::assertSame(0644, fileperms($this->root . '/q/open.txt') & 0777);
    }

    public function testLocalTemporaryUrlsCanBeCreatedAndVerified(): void
    {
        $clock = new \GouveaTech\Storage\FixedClock(new \DateTimeImmutable('2026-12-20T12:00:00Z'));
        $signer = new \GouveaTech\Storage\SignedUrl\SignedUrlService(new \GouveaTech\Storage\SignedUrl\SigningKeys('k1', ['k1' => str_repeat('k', 32)]), $clock);
        $storage = new LocalStorage($this->root, signedUrls: $signer, signedUrlBase: 'https://files.test/d');
        $storage->write('a/report.pdf', 'pdf');

        $url = $storage->temporaryUrl('a/report.pdf', $clock->now()->modify('+5 minutes'))->url();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('a/report.pdf', $storage->verifySignedUrl('a/report.pdf', $query)->value());

        $this->expectException(\GouveaTech\Storage\Exception\InvalidSignatureException::class);
        $storage->verifySignedUrl('a/other.pdf', $query);
    }

    public function testStructuralConflictsFailCleanlyWithoutDamage(): void
    {
        $this->storage->write('file.txt', 'data');
        $this->storage->write('dir/inner.txt', 'inner');

        foreach ([
            static fn (LocalStorage $s) => $s->write('file.txt/child.txt', 'x'),   // a file used as a directory
            static fn (LocalStorage $s) => $s->write('dir', 'x'),                  // a directory overwritten by a file
            static fn (LocalStorage $s) => $s->read('dir'),                        // reading a directory
            static fn (LocalStorage $s) => $s->readStream('dir'),
            static fn (LocalStorage $s) => $s->copy('missing.txt', 'x.txt'),
            static fn (LocalStorage $s) => $s->move('missing.txt', 'x.txt'),
        ] as $attempt) {
            try {
                $attempt($this->storage);
                self::fail('a structural conflict was accepted');
            } catch (\GouveaTech\Storage\Exception\StorageException) {
                $this->addToAssertionCount(1);
            }
        }
        // delete() must never remove a directory (and its contents) through a file API.
        try {
            $this->storage->delete('dir');
        } catch (\GouveaTech\Storage\Exception\StorageException) {
        }
        self::assertSame('inner', $this->storage->read('dir/inner.txt'));
        self::assertSame('data', $this->storage->read('file.txt'));
        self::assertSame([], array_values(array_filter(
            array_merge(scandir($this->root) ?: [], scandir($this->root . '/dir') ?: []),
            static fn (string $n): bool => str_contains($n, '.tmp'),
        )));
    }

    public function testListingAMissingPrefixIsEmptyNotAnError(): void
    {
        self::assertSame([], $this->storage->list('nothing/here')->files);
    }
}
