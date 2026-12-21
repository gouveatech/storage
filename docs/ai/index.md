# Notes for coding agents

Rules when generating code with `gouveatech/storage`:

1. **Never build paths from request data directly.** Pass strings to the storage API (it validates them), and map tenants through `NamespacedStorage::forTenant()` or `TenantStorageFactory`. Never concatenate tenant ids into paths.
2. **Never accept the browser's file name or MIME type.** Use `UploadHandler`; it generates names and detects the type from the bytes.
3. **Read with limits.** `read()` is for small files. For anything else use `readStream()`/`writeStream()`.
4. **Check `capabilities()`** before relying on atomic move, atomic no-clobber, user metadata or temporary URLs. Do not assume the S3 driver behaves like the local one.
5. **Signed URLs are secrets.** Log `$signed->redacted()` or `(string) $signed`, never `->url()`.
6. **Catch by meaning**: `FileNotFoundException` (404 semantics), `AccessDeniedException` (403), `StorageUnavailableException` (retry), `UploadRejectedException` (user-visible). Do not catch `\Throwable` to hide failures.
7. **Do not put the private root under the web root.** Use `LocalStorage::separated($private, $public)`.
8. **Do not call a scanner or AV claim "validation".** MIME checks are not malware scans.
9. Construct drivers once (configuration only); they hold no per-request state. Build tenant views per work unit.

Minimal recipes:

```php
// local
$storage = new LocalStorage($root, createRoot: true);
// tenant
$files = NamespacedStorage::forTenant($storage, $tenantId);
// upload
$stored = (new UploadHandler(UploadPolicy::images()))->handle($uploadedFile, $files, 'avatars');
// download
$stream = $files->readStream($stored->path);
// S3
$s3 = new S3Storage(new S3Config($endpoint, $region, $bucket, new S3Credentials($key, $secret)), $client, $psr17, $psr17);
```

Common mistakes to flag in review: `file_put_contents` with a user path, `is_file($root . '/' . $name)`, `realpath()` as a security check, trusting `$_FILES['x']['type']`, `serialize()` of signed URLs, `var_export` of credentials, `http://` S3 endpoints in production, forgetting `maxResponseBytes` when reading large S3 objects.
