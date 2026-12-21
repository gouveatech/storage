<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Integration\Core;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Storage\Integration\Multitenant\TenantStorageFactory;
use GouveaTech\Storage\SignedUrl\SignedUrlService;
use GouveaTech\Storage\StorageInterface;

/**
 * Optional bridge to gouveatech/core. The application builds the (immutable) driver and signing service; the provider
 * only publishes them. Nothing is created from environment variables or discovered implicitly, and no per-request
 * state is stored in the container.
 *
 * `TenantStorageFactory` is registered only when gouveatech/multitenant is installed.
 */
final class StorageServiceProvider implements ServiceProvider
{
    public function __construct(
        private readonly StorageInterface $storage,
        private readonly ?SignedUrlService $signedUrls = null,
        private readonly string $signedUrlBase = '',
    ) {
    }

    public function id(): string
    {
        return 'gouveatech.storage';
    }

    public function dependencies(): array
    {
        return [];
    }

    public function register(Container $container, ConfigRepository $configuration): void
    {
        $container->instance(StorageInterface::class, $this->storage);
        if ($this->signedUrls !== null) {
            $container->instance(SignedUrlService::class, $this->signedUrls);
        }
        if (class_exists(\GouveaTech\Multitenant\TenantContext::class)) {
            $storage = $this->storage;
            $signed = $this->signedUrls;
            $base = $this->signedUrlBase;
            $container->factory(
                TenantStorageFactory::class,
                static fn (): TenantStorageFactory => new TenantStorageFactory($storage, $signed, $base),
                Lifetime::SINGLETON,
            );
        }
    }

    public function boot(Application $application): void
    {
    }

    public function shutdown(Application $application): void
    {
    }
}
