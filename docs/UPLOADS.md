# Uploads

`UploadHandler` validates a PSR-7 `UploadedFileInterface` and stores it through any `StorageInterface`.

```php
$handler = new UploadHandler(UploadPolicy::images(maxBytes: 2_000_000));
try {
    $stored = $handler->handle($request->getUploadedFiles()['avatar'], $storage, 'avatars');
} catch (UploadRejectedException $rejected) {
    $message = $rejected->getMessage();   // safe for end users
    $reason  = $rejected->reason;         // stable enum for logic and metrics
}
$stored->path;       // StoragePath, e.g. avatars/3f2a…c1.png (server-generated)
$stored->mimeType;   // detected from the bytes
$stored->sha256;
```

## What is checked, in order

1. PHP upload error code (`UPLOAD_ERR_*`). `INI_SIZE` and `FORM_SIZE` become `TooLarge`, the others `TransportError`.
2. Declared size against `maxBytes` (a cheap early refusal; never trusted).
3. The stream is copied into a bounded spool. Bytes are counted *while copying* and the copy stops at `maxBytes`, so a wrong declared size cannot exhaust memory or disk. Unreadable streams become `Unreadable`.
4. Empty files are refused unless `allowEmpty`.
5. **Real type** via `finfo` on the first 256 KiB. The browser's `Content-Type` is ignored.
6. The type must be in the allow-list; the client extension must be in the list for that type (`requireExtensionMatch`, default `true`). `photo.png.php` and `photo.php.png` are judged by their *last* extension only. A script announced as `image/png` has type `text/x-php` and is refused.
7. Optional scanner hook (below). Any error is a refusal (fail closed).
8. Stored under `<directory>/<32 random hex>.<extension from the allow-list>` with `overwrite: false`.

The client file name is never used as a path. `StoredUpload::$clientFilename` is a sanitized display string only.

## Policy

```php
new UploadPolicy(
    allowed: ['pdf' => ['application/pdf'], 'csv' => ['text/csv', 'text/plain']],
    maxBytes: 5_000_000,
    allowEmpty: false,
    requireExtensionMatch: true,
    scanner: $scanner,
);
```

`UploadPolicy::images()` allows jpg, jpeg, png, gif and webp. Executable and server-side extensions (`php`, `phtml`, `phar`, `asp`, `jsp`, `cgi`, `exe`, `sh`, `bat`, `jar`, `htaccess` …) cannot be configured: the constructor throws.

## What this does not do

- It is **not** an antivirus. A file can have the right type and still be malicious (macros, polyglots, zip bombs, SVG scripts). Use a scanner.
- It does not make files safe to serve inline. Serve user content with `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, and preferably from a separate origin without cookies.
- It never executes, includes or unpacks uploaded files.
- Text types (`text/plain`, `text/csv`) are detected heuristically; allow them only where acceptable.
- Detection quality depends on the libmagic version bundled with `ext-fileinfo`.

## Scanner contract

```php
final class ClamAvScanner implements UploadScannerInterface
{
    public function scan($stream, UploadCandidate $candidate): ScanVerdict
    {
        // $stream is rewound and complete. Return ScanVerdict::Clean or ::Rejected, or throw (treated as failure).
    }
}
```

The package ships no scanner and needs no external service. Run a local engine (for example ClamAV over a socket) or call your own service; the verdict decides, the reason for a failure is `ScannerFailed` and the upload is refused.
