# Threat model

## Assets

1. Files and their confidentiality, integrity and availability.
2. Tenant isolation: tenant A must never read, list, overwrite, copy or delete tenant B's files.
3. Secrets: S3 credentials, URL signing keys, signed URLs.
4. The host: no code or file may land outside the configured root or be executed.

## Trust boundaries

| Input | Trust |
|---|---|
| Logical paths, file names, tenant identifiers, cursors, query strings of signed URLs | **Untrusted.** Validated before use. |
| Upload bytes, upload names, upload `Content-Type` | **Untrusted.** Only the bytes are used, and only to decide acceptance. |
| Configuration: local root, S3 endpoint, credentials, signing keys | **Trusted.** Comes from the operator, never from request data. |
| Processes that can write inside the local root | **Trusted as the application.** See limits. |
| S3 service responses | **Untrusted** (XML is parsed defensively, sizes bounded), but the service is trusted with the data. |

## Threats and mitigations

| Threat | Mitigation | Test |
|---|---|---|
| Path traversal (`../`, absolute, drive letters, UNC, backslashes) | `StoragePath` rejects them before any I/O | `LocalStorageTest::testHostilePathsAreRejectedBeforeAnyIo`, `testNothingIsEverWrittenOutsideTheRoot` |
| NTFS alternate data streams, reserved device names, trailing dot or space, control characters, RTL overrides, invalid UTF-8, null bytes | Same | same data set |
| Symlink / junction escape | Per-component `lstat`, root containment re-check | `testSymlinkedDirectoryInsideRootIsNotFollowed`, `testSymlinkedFileIsNotReadable`, `testWindowsJunctionInsideRootIsNotFollowed` |
| Torn or partial files, crashed writers | Exclusive temp + fsync + atomic publish, cleanup, stale temp purge | `testFailedOverwriteKeepsPreviousVersion`, `LocalConcurrencyTest` (real parallel processes) |
| Overwrite races | Hard link for no-clobber (exactly one winner) | `testNoClobberHasExactlyOneWinnerAcrossProcesses` |
| Tenant escape through ids, copies, cursors or list-filter changes | Base64 namespace; opaque cursors are bound to namespace, prefix and list options; underlying cursors are never interpreted | `NamespacedStorageTest`, `S3StorageIntegrationTest::testTenantNamespacesPaginateOpaqueS3CursorsAndRejectReuse` |
| Signed URL forgery, tampering, replay after expiry, tenant swap, operation swap, path swap | HMAC over version, operation, expiry, key id, path and identity; constant-time compare; strict parameter set | `SignedUrlServiceTest`, `NamespacedStorageTest` |
| Credential and URL leaks in logs | `SignedUrl` redacts string/debug output; `S3Credentials` redacts debug output, excludes secret/session material from direct `var_export()`, refuses serialization; errors omit URLs | `S3StorageFailureTest`, `SigV4SignerTest`, `SignedUrlServiceTest` |
| MIME spoofing, double extensions, executable uploads | Real type from bytes, allow-list, server names, executable extensions refused in configuration | `UploadHandlerTest` |
| Upload size lies, memory exhaustion | Bytes counted while copying; fixed buffers | `testSizeLimitUsesTheRealBytesNotTheDeclaredSize` |
| Copy size limits bypassed by S3 source replacement | HEAD size check followed by conditional source ETag copy; bounded move also conditionally deletes only the observed ETag; missing or invalid ETag fails closed | `S3StorageFailureTest`, `S3StorageIntegrationTest::testCopyAndMoveEnforceMaxBytesAgainstTheSourceObject` |
| Malicious S3 responses (XXE, huge or malformed XML, truncated bodies, hidden errors in 200s) | DOCTYPE/ENTITY refused, `LIBXML_NONET`, size limits, `Content-Length` check, error documents inside 2xx classified | `S3StorageFailureTest` |
| SSRF through the S3 endpoint | Endpoint is operator configuration validated strictly (origin only, no userinfo/path/query); network policy delegated to the PSR-18 client (`gouveatech/http-client` `DestinationPolicy` pins validated IPs); redirects are never followed by the driver | `testConfigRejectsDangerousEndpointsAndNames`, `testRedirectsAreNeverFollowedOrTrusted` |
| SigV4 implementation errors | Official AWS vectors, and a real server verifying every signature in CI | `SigV4SignerTest`, `S3StorageIntegrationTest` |
| Incomplete multipart uploads accumulating | Abort on any failure; documented lifecycle rule as backstop | `testFailedMultipartUploadIsAbortedAndLeavesNothing` |

## Accepted limits (stated, not hidden)

1. **Hostile writers inside the root.** PHP has no portable directory-relative, no-follow API (`openat`/`O_NOFOLLOW`), so a time-of-check/time-of-use window exists between inspecting a directory and using it. The package narrows it (components are re-validated right before use) but cannot close it. The root must be writable only by the application account. A different local user, a compromised co-located application or a bind-mounted shared directory is outside the protection.
2. **Hard links.** No-clobber and no-overwrite moves need a filesystem with hard links (NTFS and ext4 do; some network or FAT-like filesystems do not). Without them the call fails safely with `UnsupportedOperationException`.
3. **Durability.** Files are `fsync`ed; directory entries are not (PHP offers no directory `fsync`). After a power loss the previous version may reappear, but a partial one never does.
4. **Not an antivirus, not a content sanitizer.** Type checks prove the bytes look like the declared type. SVG and HTML can carry active content; serve user content with `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`, ideally from a separate origin. Use `UploadScannerInterface` for malware scanning.
5. **No encryption at rest.** Use disk or S3 server-side encryption, or `gouveatech/encryption` before writing.
6. **Signed URLs are bearer credentials.** Possession is authorization until expiry. There is no revocation list; rotate the signing key to invalidate everything, or keep lifetimes short. S3 pre-signed URLs follow AWS rules (they cannot be revoked and carry the signer's permissions).
7. **S3 consistency and semantics differ** from a filesystem; see [docs/S3.md](docs/S3.md). A bounded server-side copy and bounded move depend on the provider honoring ETag conditions. An ETag is not a universal version ID, and a bounded move can leave a completed destination copy when conditional source deletion fails.
8. **Credential inspection.** `var_export()` can show the public, non-secret access key id; the secret and session token are closure-backed and omitted. PHP reflection, a debugger or arbitrary code in the same process can inspect in-memory values. Do not expose a credential-bearing process to untrusted code.
9. **Synchronous I/O.** No cancellation or progress callbacks.
