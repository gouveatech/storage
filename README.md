# GouveaTech Storage

File storage for PHP 8.1 to 8.5: one small contract, a hardened local driver, an S3-compatible driver built on PSR-18, tenant namespaces, validated uploads and signed URLs. No AWS SDK, no framework, no required third-party services.

> **Status: 0.1.0, first stable release.** Releases follow Semantic Versioning; the public API in this document is covered by the tests and the threat model.

```bash
composer require gouveatech/storage
```

The package depends only on PHP and works standalone. Everything else is an optional integration:

| Optional piece | Needs |
|---|---|
| Real MIME detection for uploads, local MIME metadata | `ext-fileinfo` |
| S3-compatible driver | `ext-simplexml`, a PSR-18 client and PSR-17 factories (for example `gouveatech/http-client` and `nyholm/psr7`) |
| PSR-7 uploads | `psr/http-message` |
| Tenant namespaces from validated tenant contexts | `gouveatech/multitenant` |
| Service provider | `gouveatech/core` |

## Quick start

```php
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\WriteOptions;

$storage = new LocalStorage('/var/app/storage', createRoot: true);   // explicit root, never user input

$storage->write('reports/2026/summary.txt', 'hello', new WriteOptions(mimeType: 'text/plain'));
echo $storage->read('reports/2026/summary.txt');
$storage->copy('reports/2026/summary.txt', 'archive/summary.txt');

foreach ($storage->list('reports')->files as $file) {
    echo $file->path->value(), ' ', $file->size, "\n";
}
```

Runnable examples live in [examples/](examples) and are distributed with the package: standalone, PSR-7 upload, private tenant storage, HTTP download by stream, signed URL, and the S3-compatible driver.

## The contract

`StorageInterface` has one meaning on every driver; what a driver cannot guarantee is reported by `capabilities()` instead of being promised.

| Operation | Notes |
|---|---|
| `write`, `writeStream` | `WriteOptions`: `overwrite`, `mimeType`, `userMetadata`, `maxBytes`. Streams use bounded memory. |
| `read`, `readStream` | `read` has a size limit (16 MiB by default) to protect memory. |
| `exists`, `delete` | `delete` is idempotent. |
| `copy`, `move` | Respect `maxBytes` using each driver's documented checks. Never leave the namespace. `move` is atomic only where `capabilities()->atomicMove` says so. |
| `list` | Paginated (`ListOptions`: `limit`, opaque `cursor`, `recursive`); ascending byte order; files and "directories". |
| `metadata`, `size`, `mimeType` | `FileMetadata` carries what the driver really knows; `null` means unknown. |
| `temporaryUrl` (`TemporaryUrlInterface`) | Time-limited URL for reading or writing (`SignedOperation`). |

Failures are distinct exceptions, all implementing `StorageExceptionInterface`:

| Exception | Meaning |
|---|---|
| `FileNotFoundException` | The object does not exist. |
| `AccessDeniedException` | Permission or credential problem. |
| `StorageUnavailableException` | Transient: network, 5xx, 429, I/O trouble. Retrying may help. |
| `FileAlreadyExistsException` | `overwrite: false` and the target exists. |
| `FileTooLargeException` | A size limit was exceeded. |
| `UnsupportedOperationException` | The driver cannot do this (for example user metadata locally). |
| `InvalidResponseException` | The remote answered with something malformed. |
| `InvalidPathException` / `InvalidConfigurationException` | Caller error; extends `InvalidArgumentException`. |
| `UploadRejectedException` | Validation failed; `->reason` is a stable `UploadRejection` value. |
| `InvalidSignatureException` / `ExpiredSignatureException` | A signed URL is forged, mismatched or past its expiry. |

## Capabilities by driver

| | Local | S3-compatible |
|---|---|---|
| Atomic single write (readers never see partial data) | yes (temp file + rename) | yes (per object) |
| Atomic move | yes for overwriting moves (one `rename`); a no-overwrite move is hard link then unlink | no (copy + delete) |
| Atomic `overwrite: false` | yes (hard link) | only with `conditionalWrites` (`If-None-Match`) |
| User metadata | no | yes (`x-amz-meta-*`) |
| Temporary URLs | package signature (you serve the file) | native pre-signed URL (the store serves the file) |
| Server-side copy | no | yes |

Details and semantic differences: [docs/S3.md](docs/S3.md).

## Safety in one page

- **Paths** are validated value objects (`StoragePath`): no `..`, absolute paths, drive letters, backslashes, control characters, NTFS alternate data streams, Windows device names, trailing dots or spaces, or non-UTF-8 input. Nothing reaches the filesystem or a request before it passes.
- **Local driver**: explicit root, every component checked with `lstat` (symlinks and Windows junctions refused), exclusive temp files, `fsync`, restrictive permissions (`0640` files and `0750` directories for private data), atomic publication, cleanup after failures. Private and public roots are separate objects (`LocalStorage::separated`).
- **Tenants**: `NamespacedStorage` confines every call to a namespace derived from a validated identity; identifiers are base64url-encoded, so they can never add separators or dots.
- **Signed URLs**: HMAC-SHA256 bound to operation, expiry, key id, URL path and the tenant-qualified file identity; constant-time comparison; key rotation; injectable clock. A signed URL is a bearer credential. See [docs/SIGNED-URLS.md](docs/SIGNED-URLS.md).
- **Uploads**: the real type comes from the bytes, names are generated by the server, size is counted while copying, and an optional scanner hook fails closed. See [docs/UPLOADS.md](docs/UPLOADS.md).
- **S3**: endpoints are trusted configuration (HTTPS required unless explicitly relaxed), payloads are always signed, redirects are never followed, XML with a DOCTYPE is refused, errors never contain URLs or keys. Bounded server-side copies require a source ETag and conditional-copy support from the S3-compatible service.

What this package does **not** do is listed honestly in [THREAT-MODEL.md](THREAT-MODEL.md): it cannot defend against a hostile process that can write inside the configured root, it is not an antivirus, and it does not encrypt data at rest.

## Documentation

- [ARCHITECTURE.md](ARCHITECTURE.md): layers, drivers, decisions
- [THREAT-MODEL.md](THREAT-MODEL.md): trust boundaries, mitigations, accepted limits
- [SECURITY.md](SECURITY.md): reporting a vulnerability, supported versions
- [docs/S3.md](docs/S3.md), [docs/UPLOADS.md](docs/UPLOADS.md), [docs/SIGNED-URLS.md](docs/SIGNED-URLS.md), [docs/INTEGRATION.md](docs/INTEGRATION.md)
- [docs/BENCHMARKS.md](docs/BENCHMARKS.md): methodology and results
- [docs/ai/](docs/ai): rules and recipes for coding agents
- [CHANGELOG.md](CHANGELOG.md)

## Development

```bash
composer install
composer check                 # validate, lint, tests, PHPStan max, audit, example
php benchmarks/run.php         # micro-benchmarks (repository only)
```

The S3 integration tests run against a real S3-compatible server when `GT_S3_ENDPOINT`, `GT_S3_ACCESS_KEY`, `GT_S3_SECRET_KEY` and `GT_S3_BUCKET` are set (CI uses SeaweedFS, Apache-2.0). `GT_REQUIRE_S3=1` turns a missing server into a failure.

Starting with `v0.2.0`, this package is source-available under the MIT License,
Commons Clause 1.0 and GouveaTech Commercial Integration and Attribution
Addendum 1.0. The terms permit free use, modification and integration in
commercial software and SaaS, while restricting sale of the library itself or
a substantially equivalent derivative. Retain the included copyright,
license and attribution notices. This combined license is not approved by the
Open Source Initiative.

The published `v0.1.0` release remains under its original MIT terms. See
[LICENSE](LICENSE) for the complete terms for this version.
