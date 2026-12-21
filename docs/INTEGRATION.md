# Integration

Every integration is optional and uses public APIs of the other packages. The package works without them.

## gouveatech/core

```php
$core->register(new StorageServiceProvider($storage, $signedUrlService, 'https://example.com/download'));
$storage = $container->get(StorageInterface::class);
```

The provider publishes the instances you built (it creates nothing from the environment). When `gouveatech/multitenant` is installed it also registers `TenantStorageFactory` as a singleton.

## gouveatech/multitenant

```php
$factory = $container->get(TenantStorageFactory::class);
$tenantFiles = $factory->forContext($tenantContext);     // immutable NamespacedStorage under tenant/<encoded id>
```

The namespace is `TenantNamespace::prefix()`, so the file layout and the tenant identity share one definition. The factory is stateless; call it per work unit (request, job, Fiber) and never cache the result in a shared service.

## gouveatech/http-client

Pass `CurlClient` to `S3Storage`. Use a `DestinationPolicy` with the exact S3 host and port, keep redirects at zero, and set `ClientOptions::maxResponseBytes` high enough for the largest object you read. See [S3.md](S3.md).

## gouveatech/http / any PSR-7 stack

Stream a download without loading the file:

```php
$response = $psr17->createResponse(200)
    ->withBody(Nyholm\Psr7\Stream::create($storage->readStream($path)))
    ->withHeader('Content-Length', (string) $storage->size($path))
    ->withHeader('Content-Disposition', 'attachment; filename="report.csv"')
    ->withHeader('X-Content-Type-Options', 'nosniff');
```

Decide *whether the caller may download this file* before reading it; the storage layer enforces tenant confinement, not business authorization (use `gouveatech/authorization`).

## gouveatech/security, gouveatech/encryption, gouveatech/assets

Storage does not depend on them. Encrypt content before `write()` if you need encryption at rest at application level. Publish public assets with `gouveatech/assets`; use `LocalStorage::separated()` to keep private files out of the web-served public root.
