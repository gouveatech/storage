<?php
declare(strict_types=1);

namespace GouveaTech\Storage;

/**
 * The portable file-storage contract.
 *
 * Paths are validated StoragePath objects (strings are accepted and validated). Failures are reported with
 * FileNotFoundException (the file is not there), AccessDeniedException (refused) and StorageUnavailableException
 * (the backend failed or is unreachable) so callers can retry only what is retryable. `capabilities()` states what
 * the driver truly guarantees; nothing beyond it should be assumed.
 */
interface StorageInterface
{
    public function capabilities(): Capabilities;

    public function write(StoragePath|string $path, string $contents, ?WriteOptions $options = null): void;

    /**
     * Copies a readable stream to the destination in bounded chunks. The stream is read from its current position
     * and is not closed.
     *
     * @param resource $stream
     */
    public function writeStream(StoragePath|string $path, $stream, ?WriteOptions $options = null): void;

    /** Reads the whole file; throws FileTooLargeException above `$maxBytes` (driver default when null). Use streams for big files. */
    public function read(StoragePath|string $path, ?int $maxBytes = null): string;

    /**
     * A read-only stream positioned at the start. The caller closes it.
     *
     * @return resource
     */
    public function readStream(StoragePath|string $path);

    public function exists(StoragePath|string $path): bool;

    /** Idempotent: deleting a missing file succeeds. */
    public function delete(StoragePath|string $path): void;

    public function copy(StoragePath|string $source, StoragePath|string $destination, ?WriteOptions $options = null): void;

    /** Atomic only when `capabilities()->atomicMove` is true; otherwise copy followed by delete. */
    public function move(StoragePath|string $source, StoragePath|string $destination, ?WriteOptions $options = null): void;

    public function list(StoragePath|string|null $prefix = null, ?ListOptions $options = null): ListPage;

    public function metadata(StoragePath|string $path): FileMetadata;

    public function size(StoragePath|string $path): int;

    /** The detected or stored media type. */
    public function mimeType(StoragePath|string $path): string;
}
