<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Unit;

use DateTimeImmutable;
use GouveaTech\Storage\Exception\FileNotFoundException;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\InvalidPathException;
use GouveaTech\Storage\Exception\InvalidSignatureException;
use GouveaTech\Storage\FixedClock;
use GouveaTech\Storage\ListOptions;
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\NamespacedStorage;
use GouveaTech\Storage\SignedOperation;
use GouveaTech\Storage\SignedUrl\SignedUrlService;
use GouveaTech\Storage\SignedUrl\SigningKeys;
use GouveaTech\Storage\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

final class NamespacedStorageTest extends TestCase
{
    private string $root;
    private LocalStorage $inner;
    private FixedClock $clock;
    private SignedUrlService $signer;

    protected function setUp(): void
    {
        $this->root = TempDir::create();
        $this->inner = new LocalStorage($this->root);
        $this->clock = new FixedClock(new DateTimeImmutable('2026-12-20T12:00:00Z'));
        $this->signer = new SignedUrlService(new SigningKeys('k1', ['k1' => str_repeat('s', 32)]), $this->clock);
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->root);
    }

    private function tenant(string $id): NamespacedStorage
    {
        return NamespacedStorage::forTenant($this->inner, $id, $this->signer, 'https://files.test/f');
    }

    public function testTenantsCannotReadListCopyOrDeleteEachOther(): void
    {
        $a = $this->tenant('tenant-a');
        $b = $this->tenant('tenant-b');
        $a->write('secret.txt', 'A-data');
        $a->write('docs/one.txt', '1');

        self::assertFalse($b->exists('secret.txt'));
        self::assertSame([], $b->list()->files);
        try {
            $b->read('secret.txt');
            self::fail('tenant B read tenant A data');
        } catch (FileNotFoundException) {
        }
        $b->delete('secret.txt');
        self::assertSame('A-data', $a->read('secret.txt'));

        $b->write('secret.txt', 'B-data');
        $b->copy('secret.txt', 'copy.txt');
        self::assertSame('A-data', $a->read('secret.txt'));
        self::assertFalse($a->exists('copy.txt'));
        self::assertSame(['copy.txt', 'secret.txt'], array_map(static fn ($f): string => $f->path->value(), $b->list()->files));
    }

    public function testTraversalAttemptsCannotLeaveTheNamespace(): void
    {
        $a = $this->tenant('tenant-a');
        $b = $this->tenant('tenant-b');
        $b->write('target.txt', 'B');
        foreach (['../' . $this->encoded('tenant-b') . '/target.txt', '..\\x', '/etc/passwd', 'a/../../x'] as $path) {
            try {
                $a->read($path);
                self::fail('escape accepted: ' . $path);
            } catch (InvalidPathException) {
                $this->addToAssertionCount(1);
            }
        }
        // Copy and move destinations are confined too.
        $a->write('mine.txt', 'A');
        try {
            $a->copy('mine.txt', '../' . $this->encoded('tenant-b') . '/stolen.txt');
            self::fail('copy escaped');
        } catch (InvalidPathException) {
        }
        self::assertFalse($b->exists('stolen.txt'));
    }

    public function testHostileTenantIdentifiersNeverBecomePathStructure(): void
    {
        foreach (['../x', 'a/b', '..', 'con', 'C:\\x', "a\0b", 'a:b'] as $id) {
            try {
                $path = NamespacedStorage::tenantNamespace($id);
                self::assertSame(2, count($path->segments()));
                self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $path->segments()[1]);
            } catch (InvalidPathException) {
                self::assertStringContainsString("\0", $id);
            }
        }
        $this->expectException(InvalidPathException::class);
        NamespacedStorage::tenantNamespace('');
    }

    public function testDistinctTenantsGetDistinctNamespaces(): void
    {
        self::assertNotSame(
            NamespacedStorage::tenantNamespace('a')->value(),
            NamespacedStorage::tenantNamespace('A')->value(),
        );
    }

    public function testPaginationCursorsAreConfinedToTheNamespace(): void
    {
        $a = $this->tenant('tenant-a');
        $b = $this->tenant('tenant-b');
        foreach (['1', '2', '3', '4', '5'] as $n) {
            $a->write("f$n.txt", $n);
        }
        $b->write('only-b.txt', 'b');
        $seen = [];
        $cursor = null;
        do {
            $page = $a->list(null, new ListOptions(limit: 2, cursor: $cursor));
            foreach ($page->files as $f) {
                $seen[] = $f->path->value();
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        self::assertSame(['f1.txt', 'f2.txt', 'f3.txt', 'f4.txt', 'f5.txt'], $seen);

        // A cursor invented by tenant A pointing past its own keys cannot reveal tenant B's keys.
        try {
            $a->list(null, new ListOptions(cursor: '../' . $this->encoded('tenant-b') . '/only-b.txt'));
            self::fail('a traversing cursor was accepted');
        } catch (\GouveaTech\Storage\Exception\InvalidConfigurationException) {
        }
        try {
            $a->list(null, new ListOptions(cursor: 'zzz'));
            self::fail('a raw driver cursor was accepted');
        } catch (InvalidConfigurationException) {
        }
    }

    public function testOpaqueCursorIsBoundToNamespaceAndListFilters(): void
    {
        $a = $this->tenant('tenant-a');
        $b = $this->tenant('tenant-b');
        foreach (['one', 'two', 'three'] as $name) {
            $a->write($name . '.txt', $name);
        }
        $cursor = $a->list(null, new ListOptions(limit: 2))->nextCursor;
        self::assertNotNull($cursor);

        $attempts = [
            static fn () => $b->list(null, new ListOptions(limit: 2, cursor: $cursor)),
            static fn () => $a->list('nested', new ListOptions(limit: 2, cursor: $cursor)),
            static fn () => $a->list(null, new ListOptions(limit: 3, cursor: $cursor)),
            static fn () => $a->list(null, new ListOptions(limit: 2, cursor: $cursor, recursive: false)),
            static fn () => $a->list(null, new ListOptions(limit: 2, cursor: 'gts1.%')),
        ];
        foreach ($attempts as $attempt) {
            try {
                $attempt();
                self::fail('a cursor from another namespace, filter or malformed input was accepted');
            } catch (InvalidConfigurationException) {
            }
        }
    }

    public function testSignedUrlsAreBoundToTheTenant(): void
    {
        $a = $this->tenant('tenant-a');
        $b = $this->tenant('tenant-b');
        $a->write('report.pdf', 'pdf');
        $b->write('report.pdf', 'other');
        $url = $a->temporaryUrl('report.pdf', $this->clock->now()->modify('+5 minutes'))->url();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        self::assertSame('report.pdf', $a->verifySignedUrl('report.pdf', $query)->value());
        $this->expectException(InvalidSignatureException::class);
        $b->verifySignedUrl('report.pdf', $query);
    }

    public function testSignedUrlOperationMismatchFails(): void
    {
        $a = $this->tenant('tenant-a');
        $url = $a->temporaryUrl('report.pdf', $this->clock->now()->modify('+5 minutes'), SignedOperation::Read)->url();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->expectException(InvalidSignatureException::class);
        $a->verifySignedUrl('report.pdf', $query, SignedOperation::Write);
    }

    public function testSeparateInstancesShareNoMutableState(): void
    {
        $a1 = $this->tenant('tenant-a');
        $a2 = $this->tenant('tenant-a');
        $b = $this->tenant('tenant-b');
        $a1->write('x.txt', '1');
        self::assertSame('1', $a2->read('x.txt'));
        self::assertFalse($b->exists('x.txt'));
        self::assertNotSame($a1->namespace()->value(), $b->namespace()->value());
    }

    public function testMetadataReportsLogicalPathsWithoutThePrefix(): void
    {
        $a = $this->tenant('tenant-a');
        $a->write('d/e.txt', 'hello');
        $meta = $a->metadata('d/e.txt');
        self::assertSame('d/e.txt', $meta->path->value());
        self::assertSame(5, $meta->size);
        self::assertSame(['d'], array_map(static fn ($p): string => $p->value(), $a->list(null, new ListOptions(recursive: false))->directories));
    }

    private function encoded(string $id): string
    {
        return NamespacedStorage::tenantNamespace($id)->segments()[1];
    }

    public function testFibersWorkingForDifferentTenantsNeverSeeEachOther(): void
    {
        $results = [];
        $fibers = [];
        foreach (['tenant-a', 'tenant-b', 'tenant-c'] as $tenant) {
            $fibers[$tenant] = new \Fiber(function () use ($tenant, &$results): void {
                $files = $this->tenant($tenant);
                $files->write('mine.txt', $tenant);
                \Fiber::suspend();                       // another tenant runs here
                $results[$tenant] = [$files->read('mine.txt'), count($files->list()->files)];
                \Fiber::suspend();
                $files->delete('mine.txt');
            });
        }
        foreach ($fibers as $fiber) {
            $fiber->start();
        }
        foreach ($fibers as $fiber) {
            $fiber->resume();
        }
        foreach ($fibers as $fiber) {
            $fiber->resume();
        }
        self::assertSame(['tenant-a' => ['tenant-a', 1], 'tenant-b' => ['tenant-b', 1], 'tenant-c' => ['tenant-c', 1]], $results);
        self::assertSame([], $this->inner->list()->files);
    }
}
