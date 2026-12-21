<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

use DateTimeInterface;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\InvalidPathException;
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
        $cursor = $options->cursor;
        if ($cursor !== null) {
            // Cursors are opaque keys that were handed out by this namespace; anything that could address another
            // location is refused outright, and the namespace prefix is always applied.
            foreach (explode('/', $cursor) as $segment) {
                if ($segment === '..' || $segment === '.') {
                    throw new InvalidConfigurationException('The listing cursor is invalid for this namespace.');
                }
            }
            if (str_contains($cursor, "\\") || str_contains($cursor, "\0")) {
                throw new InvalidConfigurationException('The listing cursor is invalid for this namespace.');
            }
            $cursor = $this->namespace->value() . '/' . $cursor;
        }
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
        $next = $page->nextCursor;
        if ($next !== null) {
            $next = str_starts_with($next, $this->namespace->value() . '/') ? substr($next, $strip) : null;
        }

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
