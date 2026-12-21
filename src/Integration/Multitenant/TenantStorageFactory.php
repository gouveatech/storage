<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Integration\Multitenant;

use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantNamespace;
use GouveaTech\Storage\NamespacedStorage;
use GouveaTech\Storage\SignedUrl\SignedUrlService;
use GouveaTech\Storage\StorageInterface;
use GouveaTech\Storage\StoragePath;

/**
 * Optional bridge to gouveatech/multitenant. The namespace comes from the validated `TenantContext` (never from raw
 * request data) through `TenantNamespace::prefix()`, so storage layout and tenant identity share one definition.
 *
 * The factory holds no tenant state: each call returns a new immutable view, so concurrent work units (requests,
 * jobs, Fibers) cannot see each other's tenant.
 */
final class TenantStorageFactory
{
    public function __construct(
        private readonly StorageInterface $storage,
        private readonly ?SignedUrlService $signedUrls = null,
        private readonly string $signedUrlBase = '',
    ) {
    }

    public function forContext(TenantContext $context): NamespacedStorage
    {
        return new NamespacedStorage(
            $this->storage,
            StoragePath::of((new TenantNamespace($context))->prefix()),
            $this->signedUrls,
            $this->signedUrlBase,
        );
    }
}
