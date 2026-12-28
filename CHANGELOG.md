# Changelog

All notable changes follow [Keep a Changelog](https://keepachangelog.com/) and [Semantic Versioning](https://semver.org/).

## 0.2.0 - 2026-12-28

### Changed

- The license is now source-available under MIT + Commons Clause 1.0 + GouveaTech Commercial Integration and Attribution Addendum 1.0. The published `v0.1.0` release remains under its original MIT terms. Runtime code and public APIs are unchanged.

## 0.1.0 - 2026-12-21

### Added

- `StorageInterface` and capability contracts (`TemporaryUrlInterface`, `Capabilities`) with distinct failure exceptions.
- `LocalStorage`: confined root, atomic writes and no-clobber writes, bounded-memory streams, symlink and junction refusal, restrictive permissions, public and private separation, stale temporary file purge, signed URLs.
- `S3Storage`: AWS Signature Version 4 on PSR-18/PSR-17 (no AWS SDK), path-style and virtual-hosted addressing, ListObjectsV2 pagination, copy, delete, metadata, multipart upload with abort, pre-signed URLs, optional conditional writes.
- `NamespacedStorage` and `TenantStorageFactory`: tenant isolation by validated namespace.
- `SignedUrlService`, `SigningKeys`: HMAC URLs bound to operation, expiry and tenant-qualified identity, key rotation, injectable clock.
- `UploadHandler`, `UploadPolicy`, `UploadScannerInterface`: PSR-7 upload validation with real MIME detection and server-generated names.
- `StorageServiceProvider` for `gouveatech/core`.
- Examples, benchmarks, threat model, CI against a real S3-compatible server.

### Hardened before release

- Namespaced listings wrap driver cursors in opaque state bound to the namespace, prefix, recursion flag and page size; foreign, malformed and raw cursors are refused and S3 continuation tokens are passed through untouched.
- Bounded S3 `copy()` and `move()` check the size with HEAD and copy conditionally on the observed ETag; a failed or raced move never deletes an unverified source. Bounded local `move()` checks `maxBytes` before touching the source.
- `S3Credentials` keeps the secret and session token out of `var_export()`, `var_dump()`, `print_r()`, JSON and serialization.
