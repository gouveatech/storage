# GT-FRAMEWORK-016: gouveatech/storage 0.1.0 (candidate)

Agent: Claudinho. Roadmap: Onda 1, Raia 1B. Repository: https://github.com/gouveatech/storage.

**Veredito: CANDIDATO PRONTO PARA AUDITORIA.** No tag, GitHub Release or Packagist publication was created.

- **Functional SHA:** `4c3ddcbc45c7062ec15d15471b304e74ddd20174` (code, tests, docs and workflow; later commits only add this report).
- **CI of the functional SHA:** run [50700923742](https://github.com/gouveatech/storage/actions/runs/50700923742), 15 of 15 jobs green.
- **Commits:** `2d759ea` (implementation), `c35e3d1` (test harness fix found by CI), `4c3ddcb` (skip reasons in the log).

## 1. Architecture

See [ARCHITECTURE.md](../../ARCHITECTURE.md). Summary:

```
UploadHandler → NamespacedStorage → StorageInterface ── LocalStorage
                                                      └─ S3Storage (SigV4 on PSR-18 / PSR-17)
SignedUrlService + SigningKeys (HMAC URLs)      StoragePath (the only way a path enters)
StorageServiceProvider (Core)   TenantStorageFactory (Multitenant)
```

`composer.json` requires only PHP `>=8.1 <8.6`; everything else is `suggest` (fileinfo, simplexml, a PSR-18 client, `gouveatech/multitenant`, `gouveatech/core`). Dev dependencies are the published `core`, `http`, `http-client`, `multitenant` packages, Nyholm PSR-7, PHPUnit and PHPStan.

## 2. Contracts and drivers

| Contract | Purpose |
|---|---|
| `StorageInterface` | write, writeStream, read, readStream, exists, delete, copy, move, paginated list, metadata, size, mimeType, capabilities |
| `TemporaryUrlInterface` | `temporaryUrl(path, expiresAt, SignedOperation)` |
| `Capabilities` | atomic write, atomic move, atomic no-clobber, user metadata, temporary URLs, server-side copy |
| `UploadScannerInterface` | optional external scanner hook (fail closed) |
| `Clock` | injectable time (`SystemClock`, `FixedClock`) |

Failure taxonomy: `FileNotFoundException`, `AccessDeniedException`, `StorageUnavailableException`, `FileAlreadyExistsException`, `FileTooLargeException`, `UnsupportedOperationException`, `InvalidResponseException`, `UploadRejectedException` (stable `UploadRejection` enum), `InvalidSignatureException`, `ExpiredSignatureException`, `InvalidPathException`, `InvalidConfigurationException`.

Drivers: `LocalStorage` (confined root, atomic publication, public/private separation), `S3Storage` (path-style and virtual-hosted, ListObjectsV2, copy, delete, metadata, user metadata, multipart upload with abort, pre-signed URLs, optional conditional writes), `NamespacedStorage` (tenant decorator).

## 3. Capabilities and limits

| | Local | S3-compatible |
|---|---|---|
| Atomic write | yes | yes (per object) |
| Atomic move | yes with overwrite (one rename); no-overwrite is link + unlink | no (copy + delete) |
| Atomic no-clobber | yes (hard link) | only with `conditionalWrites`; otherwise HEAD then PUT |
| User metadata | no (throws) | yes |
| Temporary URLs | package HMAC (application serves) | native pre-signed |

Legitimate limits (all in [THREAT-MODEL.md](../../THREAT-MODEL.md)): PHP has no portable directory-relative no-follow API, so a hostile process that can write inside the root can race the checks; directory entries are not fsynced; hard links are required for no-clobber; the package is not an antivirus and does not encrypt at rest; signed URLs cannot be revoked individually; S3 downloads are bounded by the PSR-18 client's response buffering (see benchmarks); synchronous I/O only.

## 4. Tests and evidence

| Measure | Result |
|---|---|
| PHPUnit | 138 tests (113 unit, 25 integration). CI assertions: 1862 (Linux 8.5), 4438 (Windows 8.1), 5518 (Windows 8.5); the counts vary because the concurrency test samples readers while writers run. |
| PHPStan | level max, no baseline, no ignores, over `src`, `tests`, `examples`, `benchmarks` |
| `composer validate --strict`, `composer audit --locked`, PHP lint | clean (locally and in 10 matrix jobs) |
| Code Audit | `gtaudit scan --changed --fail-on low`: 0 findings; `git-meta` against the policy: 0 findings; CI runs the pinned v1.1.0 |
| Real S3 server | SeaweedFS 4.58 (Apache-2.0), SHA-256 pinned in the workflow, 25 of 25 tests with `--fail-on-skipped` and `GT_REQUIRE_S3=1` on PHP 8.1 and 8.5 |
| Composer consumer | `composer archive` ZIP installed in a clean project on Ubuntu and Windows, all six examples run from the installed copy; tests, benchmarks and scripts are not distributed |

Coverage by area:

- **Local driver:** binary (all 256 byte values), empty, Unicode names, 64 MiB streams with a memory bound, `maxBytes` abort leaving nothing behind, failed overwrite keeping the previous version, no-clobber, copy and move, pagination and ordering, non-recursive listings, temp files hidden from listings, stale temp purge, structural conflicts (file used as directory, reading a directory, deleting a directory), 24 hostile path classes (traversal, absolute, drive-relative, UNC, backslash, null byte, NTFS ADS, reserved device names with extensions, trailing dot and space, control characters, RTL override, invalid UTF-8, internal temp prefix), symlink and junction refusal (on Linux symlinks and POSIX modes ran; on Windows symlinks and junctions ran; Windows without symlink privilege skips them locally), four parallel PHP processes overwriting one file (readers never saw a torn file, no leftover temp files) and a no-clobber race with exactly one winner.
- **S3:** the five official SigV4 vectors (GET with Range, PUT, GET lifecycle, list objects, pre-signed GET), and a real server verifying every signature; HTTP status mapping, network failure without URL leakage, redirect refusal, truncated bodies, oversized bodies, malformed and hostile XML (DOCTYPE and ENTITY), truncated list without token, errors hidden in 200 responses (copy and complete-multipart), multipart abort on part failure and on completion failure, malformed upload ids and ETags, virtual-hosted addressing, key prefix confinement; a 12 MiB multipart upload verified byte for byte with no leftover incomplete uploads, abort on a size violation, pagination, user metadata, pre-signed URLs (valid, tampered signature, different object, wrong method, expired, upload through a pre-signed PUT), bad credentials giving `AccessDeniedException`.
- **Tenants:** isolation of read, list, delete and copy; traversal in paths and cursors; hostile identifiers; Fibers interleaving three tenants; instances sharing no state; signed URLs bound to the tenant and the operation; integration with the real `TenantContext`, `TenantNamespace` and the Core container.
- **Signed URLs:** valid, expiry at the exact second, tenant swap, operation swap both ways, path swap, tampered expiry and signature, malformed and extra parameters, key rotation and retirement, lifetime and base URL validation, weak keys, no leakage through string conversion, dumps or serialization.
- **Uploads:** accept, MIME spoofing (script announced as PNG), extension mismatch, double extensions, relaxed policy, empty file, transport errors, byte-counted size limit with a lying declared size, failing streams, scanner rejection and failure, scanner sees the complete content, executable extensions refused in configuration, hostile client names.

## 5. Benchmarks

Methodology and the reference run are in [docs/BENCHMARKS.md](../BENCHMARKS.md) (`php benchmarks/run.php`, repository only). Reference run (Windows 11, PHP 8.5.13 CLI, no OPcache, NTFS SSD, SeaweedFS on loopback): local 4 KiB write 5.1 ms (durable, includes fsync), read 0.75 ms; 64 MiB `writeStream` 231 MiB/s, `readStream` 1067 MiB/s with a peak under 2.5 MiB; URL signing 0.0096 ms; S3 4 KiB write 5.6 ms and read 3.6 ms; 32 MiB multipart upload 45 MiB/s and download 120 MiB/s. S3 downloads hold the body in memory because the PSR-18 client does (about 32 MiB peak for 32 MiB). No claim is made about other libraries.

## 6. Defects found and corrected (policy 6A)

| # | Defect | Found by | Fix and regression |
|---|---|---|---|
| 1 | `LocalStorage::temporaryUrl()` passed an empty identity to the signer, which rejects it: local signed URLs could never be created, and nothing could verify them. | Writing the signed URL documentation. | Local identity is now `local:<path>`; added `LocalStorage::verifySignedUrl()`; `testLocalTemporaryUrlsCanBeCreatedAndVerified`. |
| 2 | An error document inside a `200` answer (CopyObject, CompleteMultipartUpload) was reported as a generic rejection, so a transient `InternalError` was not recognized as `StorageUnavailableException`. | Unit tests with a scripted client. | Classification by the S3 error code for 2xx error documents; two regression tests. |
| 3 | `NamespacedStorage` accepted listing cursors containing `..` or backslashes (harmless as comparison keys, but not defence in depth). | Adversarial test review. | Cursors with dot segments, backslashes or NUL are refused; `testPaginationCursorsAreConfinedToTheNamespace`. |
| 4 | Test harness: on PHP below 8.3 `proc_close` returns -1 after `proc_get_status` already reaped the child, failing the concurrency tests on Ubuntu PHP 8.1 and 8.2 (production code was fine). | First CI run. | The exit code is taken from the first status call. CI then passed 15 of 15. |

Also corrected while building (before the first commit): PHPStan findings in own code (a null-coalesce on a key that always exists, nullable/mixed types in tests and benchmarks).

No known defect remains open.

## 7. Distribution details

- The package name directory `storage/` in the monorepo previously held runtime data of the main application (`cache/`, `logs/`, `mail/`, `private/`, `sessions/`). The package repository was initialized in the same folder and those five directories are excluded from Git (`.git/info/exclude` and `.gitignore`). They were not read, moved or committed. If the maintainers want the package in a clean folder, that move is a decision for the owner.
- Examples are distributed (`examples/`); tests, benchmarks, scripts, `.github` and `composer.lock` are `export-ignore`.

## 8. Next steps (owner's decisions)

1. Independent audit (REAUDIT).
2. After approval: tag `v0.1.0`, GitHub Release, Packagist submission.
3. Decide the folder question in section 7.
