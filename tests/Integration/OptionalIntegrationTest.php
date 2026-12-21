<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Integration;

use DateTimeImmutable;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Storage\Exception\InvalidSignatureException;
use GouveaTech\Storage\FixedClock;
use GouveaTech\Storage\Integration\Core\StorageServiceProvider;
use GouveaTech\Storage\Integration\Multitenant\TenantStorageFactory;
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\SignedUrl\SignedUrlService;
use GouveaTech\Storage\SignedUrl\SigningKeys;
use GouveaTech\Storage\StorageInterface;
use GouveaTech\Storage\Tests\Support\TempDir;
use PHPUnit\Framework\TestCase;

final class OptionalIntegrationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = TempDir::create();
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->root);
    }

    private function context(string $id): TenantContext
    {
        return new TenantContext(new Tenant(TenantId::fromText($id)));
    }

    public function testCoreProviderPublishesTheStorageAndTheTenantFactory(): void
    {
        $storage = new LocalStorage($this->root);
        $container = new Container();
        (new StorageServiceProvider($storage))->register($container, new ConfigRepository());

        self::assertSame($storage, $container->get(StorageInterface::class));
        $factory = $container->get(TenantStorageFactory::class);
        self::assertInstanceOf(TenantStorageFactory::class, $factory);
        self::assertSame($factory, $container->get(TenantStorageFactory::class));
    }

    public function testTenantFactoryIsolatesTenantsAndSignedUrlsFollowTheTenant(): void
    {
        $clock = new FixedClock(new DateTimeImmutable('2026-12-20T12:00:00Z'));
        $signer = new SignedUrlService(new SigningKeys('k1', ['k1' => random_bytes(32)]), $clock);
        $factory = new TenantStorageFactory(new LocalStorage($this->root), $signer, 'https://files.test/download');

        $acme = $factory->forContext($this->context('acme'));
        $globex = $factory->forContext($this->context('globex'));
        $acme->write('invoice.pdf', 'acme data');
        self::assertFalse($globex->exists('invoice.pdf'));
        self::assertSame([], $globex->list()->files);

        $url = $acme->temporaryUrl('invoice.pdf', $clock->now()->modify('+5 minutes'))->url();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('invoice.pdf', $acme->verifySignedUrl('invoice.pdf', $query)->value());
        $this->expectException(InvalidSignatureException::class);
        $globex->verifySignedUrl('invoice.pdf', $query);
    }

    public function testHostileTenantIdentifiersCannotEscapeTheirNamespaceOnDisk(): void
    {
        $factory = new TenantStorageFactory(new LocalStorage($this->root));
        foreach (['x..y', 'CON', 'a.b', 'aux.txt', 'Zm9v'] as $id) {
            $factory->forContext($this->context($id))->write('f.txt', $id);
        }
        $top = array_values(array_diff(scandir($this->root) ?: [], ['.', '..']));
        self::assertSame(['tenant'], $top);
        self::assertCount(5, array_diff(scandir($this->root . '/tenant') ?: [], ['.', '..']));
    }
}
