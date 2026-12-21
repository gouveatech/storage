# Signed URLs

Two mechanisms exist, depending on who serves the bytes.

| | Package signature (`SignedUrlService`) | S3 pre-signed URL (`S3Storage::temporaryUrl`) |
|---|---|---|
| Who serves the file | **Your application** (a controller verifies, then streams) | The object store |
| Used by | `LocalStorage`, `NamespacedStorage`, any driver | `S3Storage` |
| Bound to | operation, expiry, key id, URL path, tenant-qualified identity | AWS rules (object, method, expiry, credentials) |

## A signed URL is a credential

Whoever holds the URL can perform the signed operation until it expires. Therefore:

- serve it over HTTPS only and keep lifetimes short (`SignedUrlService` caps at 7 days; default policy is yours);
- never log or print it. `SignedUrl::__toString()`, `var_dump` and `print_r` show only `redacted()`; `serialize()` throws; exceptions never contain a URL;
- there is no per-URL revocation: rotate the signing key to invalidate everything.

## Package signatures

```php
$keys   = new SigningKeys('k2', ['k1' => $oldSecret, 'k2' => $newSecret]);   // ≥ 32 bytes each; one active key signs, all verify
$signer = new SignedUrlService($keys, new SystemClock());
$files  = NamespacedStorage::forTenant($disk, $tenantId, $signer, 'https://example.com/download');

$url = $files->temporaryUrl('invoices/1.pdf', new DateTimeImmutable('+10 minutes'));   // SignedOperation::Read by default

// In the controller behind /download/invoices/1.pdf:
$files->verifySignedUrl($path, $request->getQueryParams(), SignedOperation::Read);     // throws InvalidSignatureException / ExpiredSignatureException
```

The signature is `HMAC-SHA256(secret_kid, "GTSU1" ‖ operation ‖ expiry ‖ kid ‖ len:path ‖ len:subject)` encoded as base64url, where *subject* is the identity that **the server** reconstructs: for a tenant it is the namespace-qualified storage key, for a plain local storage `local:<path>`. Consequences, all covered by tests:

- changing the path, operation, expiry, key id or any character of the signature fails;
- a URL minted for tenant A fails for tenant B (different subject) even with the same path;
- a read URL fails as a write URL and vice versa;
- the query must contain exactly `op`, `exp`, `kid`, `sig`; anything extra is refused;
- comparison uses `hash_equals`; the clock is injectable (`FixedClock`).

Verification checks the signature *before* the expiry, so an unauthenticated caller cannot learn whether a forged URL "would have been valid".

## Rotation

Add the new key, make it active, keep the old key for as long as old URLs may live, then remove it.

## S3 pre-signed URLs

`S3Storage::temporaryUrl()` signs `host` only and uses `UNSIGNED-PAYLOAD`, 1 second to 7 days. Credentials from temporary sessions (STS) limit the effective lifetime to the session. Tampering with any parameter or the path makes the store answer 403 (tested against a real server, including expiry, wrong object and wrong method).
