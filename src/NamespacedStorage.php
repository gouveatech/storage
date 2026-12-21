<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use DateTimeInterface;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\InvalidPathException;
use GouveaTech\Storage\Exception\InvalidResponseException;
use GouveaTech\Storage\Exception\UnsupportedOperationException;
use GouveaTech\Storage\SignedUrl\SignedUrlService;

/**
 * Confines every operation of an inner storage to one namespace prefix such as `tenants/<encoded id>`.
 *
 * The decorator is immutable and stateless, so work units never share mutable state. Callers pass logical paths
 * without the prefix; the prefix is added here, can never be removed or escaped (paths are validated, `..` is
 * impossible), and listings, cursors and results are translated back. Create one instance per tenant per work unit
 * from a validated tenant identity; never build the prefix from raw request input.
 */
final class NamespacedStorage implements StorageInterface, TemporaryUrlInterface
{
    private const LIST_CURSOR_PREFIX = 'gts1.';
    private const MAX_LIST_CURSOR_BYTES = 4096;

    private readonly StoragePath $namespace;

    public function __construct(
        private readonly StorageInterface $inner,
        StoragePath|string $namespace,
        private readonly ?SignedUrlService $signedUrls = null,
        private readonly string $signedUrlBase = '',
    ) {
        $namespace = StoragePath::from($namespace);
        if ($namespace->isRoot()) {
            throw new InvalidConfigurationException('A namespace must not be empty.');
        }
        $this->namespace = $namespace;
    }

    /**
     * Derives a safe namespace from an arbitrary tenant identifier: it is base64url encoded, so no input can
     * introduce separators, dots or reserved names.
     */
    public static function tenantNamespace(string $tenantId, string $root = 'tenants'): StoragePath
    {
        if ($tenantId === '' || strlen($tenantId) > 255 || preg_match('/[\x00-\x1f\x7f]/', $tenantId) === 1) {
            throw new InvalidPathException('The tenant identifier is empty, too long or contains control characters.');
        }

        return StoragePath::of($root . '/' . rtrim(strtr(base64_encode($tenantId), '+/', '-_'), '='));
    }

    public static function forTenant(
        StorageInterface $inner,
        string $tenantId,
        ?SignedUrlService $signedUrls = null,
        string $signedUrlBase = '',
    ): self {
        return new self($inner, self::tenantNamespace($tenantId), $signedUrls, $signedUrlBase);
    }

    public function namespace(): StoragePath
    {
        return $this->namespace;
    }

    public function capabilities(): Capabilities
    {
        $inner = $this->inner->capabilities();

        return new Capabilities(
            $inner->atomicWrites,
            $inner->atomicMove,
            $inner->noClobberWrites,
            $inner->userMetadata,
            $this->signedUrls !== null || ($inner->temporaryUrls && $this->inner instanceof TemporaryUrlInterface),
            $inner->serverSideCopy,
        );
    }

    public function write(StoragePath|string $path, string $contents, ?WriteOptions $options = null): void
    {
        $this->inner->write($this->full($path), $contents, $options);
    }

    public function writeStream(StoragePath|string $path, $stream, ?WriteOptions $options = null): void
    {
        $this->inner->writeStream($this->full($path), $stream, $options);
    }

    public function read(StoragePath|string $path, ?int $maxBytes = null): string
    {
        return $this->inner->read($this->full($path), $maxBytes);
    }

    public function readStream(StoragePath|string $path)
    {
        return $this->inner->readStream($this->full($path));
    }

    public function exists(StoragePath|string $path): bool
    {
        return $this->inner->exists($this->full($path));
    }

    public function delete(StoragePath|string $path): void
    {
        $this->inner->delete($this->full($path));
    }

    public function copy(StoragePath|string $source, StoragePath|string $destination, ?WriteOptions $options = null): void
    {
        $this->inner->copy($this->full($source), $this->full($destination), $options);
    }

    public function move(StoragePath|string $source, StoragePath|string $destination, ?WriteOptions $options = null): void
    {
        $this->inner->move($this->full($source), $this->full($destination), $options);
    }

    public function list(StoragePath|string|null $prefix = null, ?ListOptions $options = null): ListPage
    {
        $logical = $prefix === null ? StoragePath::root() : ($prefix instanceof StoragePath ? $prefix : StoragePath::prefix($prefix));
        $full = $logical->isRoot() ? $this->namespace : $this->namespace->join($logical);
        $options ??= new ListOptions();
        $cursor = $options->cursor === null
            ? null
            : $this->decodeListCursor($options->cursor, $logical->value(), $options);
        $page = $this->inner->list($full, new ListOptions($options->limit, $cursor, $options->recursive));

        $strip = strlen($this->namespace->value()) + 1;
        $files = [];
        foreach ($page->files as $file) {
            $files[] = new FileMetadata(
                StoragePath::of(substr($file->path->value(), $strip)),
                $file->size,
                $file->lastModified,
                $file->mimeType,
                $file->etag,
                $file->userMetadata,
            );
        }
        $directories = [];
        foreach ($page->directories as $directory) {
            $directories[] = StoragePath::of(substr($directory->value(), $strip));
        }
        $next = $page->nextCursor === null
            ? null
            : $this->encodeListCursor($page->nextCursor, $logical->value(), $options);

        return new ListPage($files, $directories, $next);
    }

    public function metadata(StoragePath|string $path): FileMetadata
    {
        $logical = StoragePath::from($path);
        $meta = $this->inner->metadata($this->full($logical));

        return new FileMetadata($logical, $meta->size, $meta->lastModified, $meta->mimeType, $meta->etag, $meta->userMetadata);
    }

    public function size(StoragePath|string $path): int
    {
        return $this->inner->size($this->full($path));
    }

    public function mimeType(StoragePath|string $path): string
    {
        return $this->inner->mimeType($this->full($path));
    }

    public function temporaryUrl(
        StoragePath|string $path,
        DateTimeInterface $expiresAt,
        SignedOperation $operation = SignedOperation::Read,
    ): SignedUrl {
        $logical = $this->filePath($path);
        if ($this->signedUrls !== null) {
            return $this->signedUrls->create($this->signedUrlBase, $logical, $this->full($logical)->value(), $operation, $expiresAt);
        }
        if ($this->inner instanceof TemporaryUrlInterface) {
            return $this->inner->temporaryUrl($this->full($logical), $expiresAt, $operation);
        }

        throw new UnsupportedOperationException('The underlying storage cannot create temporary URLs.');
    }

    /**
     * Verifies a signed URL that this namespace minted. The subject is rebuilt from this namespace, so a URL signed
     * for another tenant fails here.
     *
     * @param array<array-key, mixed> $query
     * @throws \GouveaTech\Storage\Exception\SignedUrlException
     */
    public function verifySignedUrl(StoragePath|string $path, array $query, SignedOperation $operation = SignedOperation::Read): StoragePath
    {
        if ($this->signedUrls === null) {
            throw new UnsupportedOperationException('This namespace has no signed URL service.');
        }
        $logical = $this->filePath($path);
        $this->signedUrls->verify($logical, $this->full($logical)->value(), $query, $operation);

        return $logical;
    }

    /**
     * Wraps the driver's cursor without interpreting it. The wrapper binds it to this namespace and the exact list
     * filters, while the inner cursor remains opaque (for example, an S3 continuation token).
     */
    private function encodeListCursor(string $cursor, string $prefix, ListOptions $options): string
    {
        if ($cursor === '') {
            throw new InvalidResponseException('The storage returned an empty listing cursor.');
        }
        try {
            $payload = json_encode([
                'v' => 1,
                'n' => $this->namespace->value(),
                'p' => $prefix,
                'r' => $options->recursive,
                'l' => $options->limit,
                'c' => self::base64UrlEncode($cursor),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $failure) {
            throw new InvalidResponseException('The storage returned a listing cursor that cannot be encoded.', 0, $failure);
        }

        $wrapped = self::LIST_CURSOR_PREFIX . self::base64UrlEncode($payload);
        if (strlen($wrapped) > self::MAX_LIST_CURSOR_BYTES) {
            throw new InvalidResponseException('The storage returned a listing cursor that exceeds the supported size.');
        }

        return $wrapped;
    }

    private function decodeListCursor(string $wrapped, string $prefix, ListOptions $options): string
    {
        if (strlen($wrapped) > self::MAX_LIST_CURSOR_BYTES || !str_starts_with($wrapped, self::LIST_CURSOR_PREFIX)) {
            throw new InvalidConfigurationException('The listing cursor is invalid for this namespace or filter.');
        }
        $payloadBytes = self::base64UrlDecode(substr($wrapped, strlen(self::LIST_CURSOR_PREFIX)));
        if ($payloadBytes === null) {
            throw new InvalidConfigurationException('The listing cursor is malformed.');
        }
        try {
            $payload = json_decode($payloadBytes, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidConfigurationException('The listing cursor is malformed.');
        }
        if (!is_array($payload) || count($payload) !== 6
            || !array_key_exists('v', $payload) || $payload['v'] !== 1
            || !array_key_exists('n', $payload) || $payload['n'] !== $this->namespace->value()
            || !array_key_exists('p', $payload) || $payload['p'] !== $prefix
            || !array_key_exists('r', $payload) || $payload['r'] !== $options->recursive
            || !array_key_exists('l', $payload) || $payload['l'] !== $options->limit
            || !array_key_exists('c', $payload) || !is_string($payload['c'])
        ) {
            throw new InvalidConfigurationException('The listing cursor is invalid for this namespace or filter.');
        }
        $cursor = self::base64UrlDecode($payload['c']);
        if ($cursor === null || $cursor === '' || strlen($cursor) > self::MAX_LIST_CURSOR_BYTES
            || preg_match('/[\x00-\x1f\x7f]/', $cursor) === 1
        ) {
            throw new InvalidConfigurationException('The listing cursor is malformed.');
        }

        return $cursor;
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/\A[A-Za-z0-9_-]+\z/D', $value) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded !== false && self::base64UrlEncode($decoded) === $value ? $decoded : null;
    }

    private function filePath(StoragePath|string $path): StoragePath
    {
        $path = StoragePath::from($path);
        if ($path->isRoot()) {
            throw new InvalidPathException('A file path is required.');
        }

        return $path;
    }

    private function full(StoragePath|string $path): StoragePath
    {
        return $this->namespace->join($this->filePath($path));
    }
}
