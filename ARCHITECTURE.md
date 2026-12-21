# Architecture

## Goals

One contract for storing files that is honest about what each backend can promise, safe by construction (paths, tenants, uploads, URLs), and light: PHP only, everything else optional.

## Layers

```
application
   │  UploadHandler ─ validates PSR-7 uploads, names files, calls ↓
   ▼
NamespacedStorage            tenant / namespace confinement, signed URL verification
   ▼
StorageInterface  ◄── Capabilities, WriteOptions, ListOptions, FileMetadata, ListPage
   ├── LocalStorage          filesystem root, atomic publication, lstat confinement
   └── S3Storage             SigV4 + PSR-18/PSR-17, multipart, pre-signed URLs
SignedUrlService / SigningKeys   HMAC URLs for files the application serves itself
StoragePath                  the only way a path enters the system
```

`NamespacedStorage` implements `StorageInterface` too, so it decorates any driver. Core and Multitenant integrations are thin: `StorageServiceProvider` publishes instances, `TenantStorageFactory` builds one immutable `NamespacedStorage` per tenant context.

## Decisions

1. **Validated paths, not strings.** `StoragePath` normalizes nothing and rejects anything ambiguous. Drivers accept `StoragePath|string` and validate strings immediately. Because every operation goes through it, traversal protection does not depend on each driver remembering to check.
2. **Capabilities instead of promises.** `Capabilities` states atomic writes, atomic move, atomic no-clobber, user metadata, temporary URLs and server-side copy. S3 `move` is copy + delete and says so; no-clobber on S3 is atomic only when the service honours `If-None-Match` (`conditionalWrites`), otherwise a HEAD check precedes the write and `noClobberWrites` is `false`.
3. **Error taxonomy.** Not found, access denied, unavailable, already exists, too large, unsupported and invalid response are separate types so callers can retry the right ones. Messages carry the HTTP status and S3 error code but never URLs, keys or response bodies.
4. **Local atomicity.** A write creates an exclusive temp file (`.gt-storage-<random>.tmp`) in the destination directory, copies in 64 KiB chunks, `fflush` + `fsync`, applies the mode, then publishes with `rename` (overwrite) or a hard link (no-overwrite, the only portable atomic create-if-absent). On Windows `rename` is retried a bounded number of times because an antivirus or another reader can briefly hold the target. Any failure removes the temp file.
5. **Confinement by `lstat`.** Each directory component below the root is inspected with `lstat`; symbolic links, Windows junctions (reported by `lstat` as neither file nor directory type) and non-directories are refused, and resolved paths are re-checked against the root. A trailing separator is never used when checking a component, because POSIX `lstat` would then follow a link.
6. **Streams with fixed memory.** Copies use one 64 KiB buffer. S3 writes buffer one part (default 8 MiB, configurable, minimum 5 MiB) because every payload is hashed and signed; objects larger than one part use multipart upload, aborted on any failure.
7. **Signed URLs are verified, not decoded.** `SignedUrlService::verify()` recomputes the signature from the *current* request path and the identity the server derives itself (for tenants: the namespace-qualified key). A URL minted for one tenant, path or operation fails for another.
8. **Uploads are inputs, not files.** `UploadHandler` copies into a bounded spool while counting bytes and hashing, detects the type from the bytes, selects the stored extension from the allow-list, generates a random name, optionally calls a scanner, and only then writes to storage.
9. **Optional everything.** `composer.json` requires only PHP. Drivers and bridges `suggest` their dependencies; classes that need an extension fail at construction with a clear message.

## Concurrency and work units

All value objects are immutable. Drivers hold configuration only; `LocalStorage` has no per-call state, `S3Storage` keeps no connection state (the injected PSR-18 client owns it), and `NamespacedStorage` holds only a prefix. Fibers, jobs and requests therefore cannot observe each other's tenant. `TenantStorageFactory` returns a new view per call.

## Extending

Implement `StorageInterface` (and `TemporaryUrlInterface` if you can). Report honest `Capabilities`, use `StoragePath` for every key, and map failures to the exception taxonomy. Run the same behavioural expectations as `tests/Unit/LocalStorageTest.php` against the new driver.
