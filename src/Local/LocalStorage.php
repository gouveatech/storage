<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Local;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use GouveaTech\Storage\Capabilities;
use GouveaTech\Storage\Exception\AccessDeniedException;
use GouveaTech\Storage\Exception\FileAlreadyExistsException;
use GouveaTech\Storage\Exception\FileNotFoundException;
use GouveaTech\Storage\Exception\FileTooLargeException;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\InvalidPathException;
use GouveaTech\Storage\Exception\StorageException;
use GouveaTech\Storage\Exception\StorageUnavailableException;
use GouveaTech\Storage\Exception\UnsupportedOperationException;
use GouveaTech\Storage\FileMetadata;
use GouveaTech\Storage\Internal\MimeDetector;
use GouveaTech\Storage\Internal\Streams;
use GouveaTech\Storage\ListOptions;
use GouveaTech\Storage\ListPage;
use GouveaTech\Storage\SignedOperation;
use GouveaTech\Storage\SignedUrl;
use GouveaTech\Storage\SignedUrl\SignedUrlService;
use GouveaTech\Storage\StorageInterface;
use GouveaTech\Storage\StoragePath;
use GouveaTech\Storage\TemporaryUrlInterface;
use GouveaTech\Storage\Visibility;
use GouveaTech\Storage\WriteOptions;
use Throwable;

/**
 * Local filesystem driver confined to one explicitly configured root.
 *
 * - Writes go to an exclusive temporary file in the destination directory, are flushed and `fsync`ed, get restrictive
 *   permissions, and are published with an atomic rename (overwrite) or hard link (no-overwrite). A failed or
 *   interrupted write removes its temporary file and leaves the previous content untouched.
 * - Every path component is checked with lstat: symbolic links, Windows junctions and non-directories are refused.
 * - Streams are copied in 64 KiB chunks; memory use does not depend on the file size.
 *
 * Trust boundary: PHP has no portable directory-relative, no-follow API, so a hostile process that can write inside
 * the root can still race a check. The root must be writable only by the application account.
 */
final class LocalStorage implements StorageInterface, TemporaryUrlInterface
{
    private const RENAME_ATTEMPTS = 12;
    private const HEAD_BYTES = 262144;

    private readonly string $root;
    private readonly int $fileMode;
    private readonly int $directoryMode;

    public function __construct(
        string $root,
        private readonly Visibility $visibility = Visibility::Private,
        private readonly ?SignedUrlService $signedUrls = null,
        private readonly string $signedUrlBase = '',
        private readonly int $defaultMaxReadBytes = 16_777_216,
        bool $createRoot = false,
    ) {
        if ($root === '' || str_contains($root, "\0")) {
            throw new InvalidConfigurationException('A local storage root must be configured explicitly.');
        }
        if ($defaultMaxReadBytes < 1) {
            throw new InvalidConfigurationException('The default read limit must be positive.');
        }
        $trimmed = self::trimSeparators($root);
        if ($createRoot && !is_dir($trimmed) && !@mkdir($trimmed, $visibility->directoryMode(), true) && !is_dir($trimmed)) {
            throw new InvalidConfigurationException('The local storage root could not be created.');
        }
        $real = realpath($trimmed);
        if ($real === false || !self::isPlainDirectory($trimmed)) {
            throw new InvalidConfigurationException('The local storage root must be an existing real directory, not a link or junction.');
        }
        $this->root = self::trimSeparators($real);
        $this->fileMode = $visibility->fileMode();
        $this->directoryMode = $visibility->directoryMode();
        if ($signedUrls !== null && ($signedUrlBase === '' || preg_match('#\Ahttps?://#', $signedUrlBase) !== 1 && !str_starts_with($signedUrlBase, '/'))) {
            throw new InvalidConfigurationException('Signed local URLs need an absolute or origin-relative base URL.');
        }
    }

    /**
     * Builds a private and a public local storage and proves their roots are disjoint, so a private file can never
     * be reachable through the web-served public root.
     *
     * @return array{private: self, public: self}
     */
    public static function separated(string $privateRoot, string $publicRoot, bool $createRoots = false): array
    {
        $private = new self($privateRoot, Visibility::Private, createRoot: $createRoots);
        $public = new self($publicRoot, Visibility::Public, createRoot: $createRoots);
        $privateReal = $private->root . DIRECTORY_SEPARATOR;
        $publicReal = $public->root . DIRECTORY_SEPARATOR;
        $cmp = DIRECTORY_SEPARATOR === '\\' ? 'strncasecmp' : 'strncmp';
        if ($cmp($privateReal, $publicReal, min(strlen($privateReal), strlen($publicReal))) === 0) {
            throw new InvalidConfigurationException('The private and public roots must not be the same or nested.');
        }

        return ['private' => $private, 'public' => $public];
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            atomicWrites: true,
            atomicMove: true,
            noClobberWrites: true,
            userMetadata: false,
            temporaryUrls: $this->signedUrls !== null,
            serverSideCopy: false,
        );
    }

    public function write(StoragePath|string $path, string $contents, ?WriteOptions $options = null): void
    {
        $path = $this->filePath($path);
        $options ??= new WriteOptions();
        $this->assertNoUserMetadata($options);
        if ($options->maxBytes !== null && strlen($contents) > $options->maxBytes) {
            throw new FileTooLargeException('The data exceeds the configured size limit.');
        }
        $this->publish($path, $options, static function ($handle) use ($contents): void {
            Streams::writeAll($handle, $contents);
        });
    }

    public function writeStream(StoragePath|string $path, $stream, ?WriteOptions $options = null): void
    {
        $path = $this->filePath($path);
        $options ??= new WriteOptions();
        $this->assertNoUserMetadata($options);
        Streams::assertReadable($stream);
        $this->publish($path, $options, static function ($handle) use ($stream, $options): void {
            Streams::copy($stream, $handle, $options->maxBytes);
        });
    }

    public function read(StoragePath|string $path, ?int $maxBytes = null): string
    {
        $limit = $maxBytes ?? $this->defaultMaxReadBytes;
        if ($limit < 0) {
            throw new InvalidConfigurationException('The read limit must not be negative.');
        }
        $handle = $this->readStream($path);
        try {
            $content = stream_get_contents($handle, $limit + 1);
            if (!is_string($content)) {
                throw new StorageUnavailableException('The file could not be read.');
            }
            if (strlen($content) > $limit) {
                throw new FileTooLargeException('The file is larger than the read limit; use readStream().');
            }

            return $content;
        } finally {
            fclose($handle);
        }
    }

    public function readStream(StoragePath|string $path)
    {
        $path = $this->filePath($path);
        $absolute = $this->locateExisting($path);
        $handle = @fopen($absolute, 'rb');
        if (!is_resource($handle)) {
            throw $this->failure($absolute, 'The file could not be opened.');
        }
        $opened = fstat($handle);
        clearstatcache(true, $absolute);
        $current = @lstat($absolute);
        if (!is_array($opened) || !is_array($current) || is_link($absolute) || !self::sameFile($opened, $current)) {
            fclose($handle);
            throw new AccessDeniedException('The file changed while it was being opened.');
        }

        return $handle;
    }

    public function exists(StoragePath|string $path): bool
    {
        $path = $this->filePath($path);
        try {
            $this->locateExisting($path);
        } catch (FileNotFoundException) {
            return false;
        }

        return true;
    }

    public function delete(StoragePath|string $path): void
    {
        $path = $this->filePath($path);
        try {
            $absolute = $this->locateExisting($path);
        } catch (FileNotFoundException) {
            return;
        }
        if (!@unlink($absolute)) {
            clearstatcache(true, $absolute);
            if (!file_exists($absolute)) {
                return;
            }
            throw $this->failure($absolute, 'The file could not be deleted.');
        }
    }

    public function copy(StoragePath|string $source, StoragePath|string $destination, ?WriteOptions $options = null): void
    {
        $source = $this->filePath($source);
        $destination = $this->filePath($destination);
        $options ??= new WriteOptions();
        $this->assertNoUserMetadata($options);
        $input = $this->readStream($source);
        try {
            $this->publish($destination, $options, static function ($handle) use ($input, $options): void {
                Streams::copy($input, $handle, $options->maxBytes);
            });
        } finally {
            fclose($input);
        }
    }

    public function move(StoragePath|string $source, StoragePath|string $destination, ?WriteOptions $options = null): void
    {
        $source = $this->filePath($source);
        $destination = $this->filePath($destination);
        $options ??= new WriteOptions();
        $this->assertNoUserMetadata($options);
        $from = $this->locateExisting($source);
        if ($source->equals($destination)) {
            return;
        }
        if ($options->maxBytes !== null) {
            clearstatcache(true, $from);
            $stat = @lstat($from);
            if ($stat === false) {
                throw new FileNotFoundException('The file does not exist.');
            }
            if (is_link($from) || ($stat['mode'] & 0170000) !== 0100000) {
                throw new AccessDeniedException('The source is a link or not a regular file.');
            }
            if ((int) $stat['size'] > $options->maxBytes) {
                throw new FileTooLargeException('The source file exceeds the configured move size limit.');
            }
        }
        $parent = $this->prepareParent($destination, true);
        $target = $parent . DIRECTORY_SEPARATOR . $destination->name();
        $this->assertTargetReplaceable($target);
        if (!$options->overwrite) {
            if (!@link($from, $target)) {
                clearstatcache(true, $target);
                if (file_exists($target) || is_link($target)) {
                    throw new FileAlreadyExistsException('The destination already exists.');
                }
                throw new UnsupportedOperationException('The filesystem does not support the hard links needed for an atomic no-overwrite move.');
            }
            if (!@unlink($from)) {
                @unlink($target);
                throw $this->failure($from, 'The source could not be removed after linking.');
            }

            return;
        }
        $this->renameWithRetry($from, $target);
    }

    public function list(StoragePath|string|null $prefix = null, ?ListOptions $options = null): ListPage
    {
        $prefixPath = $prefix === null ? StoragePath::root() : ($prefix instanceof StoragePath ? $prefix : StoragePath::prefix($prefix));
        $options ??= new ListOptions();
        $directory = $this->locateDirectory($prefixPath);
        if ($directory === null) {
            return new ListPage([], [], null);
        }

        $relativePrefix = $prefixPath->isRoot() ? '' : $prefixPath->value() . '/';
        $entries = [];
        $this->collect($directory, $relativePrefix, $options, $entries, $options->limit + 1);

        $truncated = count($entries) > $options->limit;
        if ($truncated) {
            $entries = array_slice($entries, 0, $options->limit);
        }
        $files = [];
        $directories = [];
        $lastKey = null;
        foreach ($entries as $entry) {
            $lastKey = $entry['key'];
            if ($entry['directory']) {
                $directories[] = StoragePath::of(rtrim($entry['key'], '/'));
            } else {
                $files[] = new FileMetadata(
                    StoragePath::of($entry['key']),
                    $entry['size'],
                    (new DateTimeImmutable('@' . $entry['mtime']))->setTimezone(new DateTimeZone('UTC')),
                );
            }
        }

        return new ListPage($files, $directories, $truncated ? $lastKey : null);
    }

    public function metadata(StoragePath|string $path): FileMetadata
    {
        $path = $this->filePath($path);
        $handle = $this->readStream($path);
        try {
            $stat = fstat($handle);
            if (!is_array($stat)) {
                throw new StorageUnavailableException('The file could not be inspected.');
            }
            $head = stream_get_contents($handle, min($stat['size'], self::HEAD_BYTES));

            return new FileMetadata(
                $path,
                (int) $stat['size'],
                (new DateTimeImmutable('@' . (int) $stat['mtime']))->setTimezone(new DateTimeZone('UTC')),
                is_string($head) ? MimeDetector::detect($head) : null,
            );
        } finally {
            fclose($handle);
        }
    }

    public function size(StoragePath|string $path): int
    {
        return $this->metadata($path)->size;
    }

    public function mimeType(StoragePath|string $path): string
    {
        if (!MimeDetector::available()) {
            throw new UnsupportedOperationException('ext-fileinfo is required to detect media types.');
        }

        return $this->metadata($path)->mimeType ?? 'application/octet-stream';
    }

    public function temporaryUrl(
        StoragePath|string $path,
        DateTimeInterface $expiresAt,
        SignedOperation $operation = SignedOperation::Read,
    ): SignedUrl {
        if ($this->signedUrls === null) {
            throw new UnsupportedOperationException('This local storage was created without a signed URL service.');
        }

        $file = $this->filePath($path);

        return $this->signedUrls->create($this->signedUrlBase, $file, self::signedSubject($file), $operation, $expiresAt);
    }

    /**
     * Verifies a signed URL created by `temporaryUrl()` for this storage. Call it in the controller that serves the
     * file and only then read it. `$query` is the parsed query string of the request.
     *
     * @param array<array-key, mixed> $query
     * @throws \GouveaTech\Storage\Exception\SignedUrlException
     */
    public function verifySignedUrl(StoragePath|string $path, array $query, SignedOperation $operation = SignedOperation::Read): StoragePath
    {
        if ($this->signedUrls === null) {
            throw new UnsupportedOperationException('This local storage was created without a signed URL service.');
        }
        $file = $this->filePath($path);
        $this->signedUrls->verify($file, self::signedSubject($file), $query, $operation);

        return $file;
    }

    private static function signedSubject(StoragePath $path): string
    {
        return 'local:' . $path->value();
    }

    /**
     * Deletes temporary files left by crashed writers. Files younger than `$olderThanSeconds` (minimum 300) are kept
     * because a live writer may still own them. Returns the number of files removed.
     */
    public function purgeStaleTemporaryFiles(int $olderThanSeconds = 3600): int
    {
        if ($olderThanSeconds < 300) {
            throw new InvalidConfigurationException('Refusing to purge temporary files younger than five minutes.');
        }

        return $this->purge($this->root, time() - $olderThanSeconds, 0);
    }

    // ------------------------------------------------------------------ internals

    private function filePath(StoragePath|string $path): StoragePath
    {
        $path = StoragePath::from($path);
        if ($path->isRoot()) {
            throw new InvalidPathException('A file path is required.');
        }

        return $path;
    }

    private function assertNoUserMetadata(WriteOptions $options): void
    {
        if ($options->userMetadata !== []) {
            throw new UnsupportedOperationException('The local driver does not persist user metadata.');
        }
    }

    /**
     * Creates the temporary file, lets `$fill` write it, then publishes it atomically.
     *
     * @param callable(resource): void $fill
     */
    private function publish(StoragePath $path, WriteOptions $options, callable $fill): void
    {
        $parent = $this->prepareParent($path, true);
        $target = $parent . DIRECTORY_SEPARATOR . $path->name();
        $this->assertTargetReplaceable($target);

        $temporary = $parent . DIRECTORY_SEPARATOR . StoragePath::TEMPORARY_PREFIX . bin2hex(random_bytes(16)) . '.tmp';
        $handle = @fopen($temporary, 'xb');
        if (!is_resource($handle)) {
            throw $this->failure($parent, 'A temporary file could not be created.');
        }
        $closed = false;
        try {
            $fill($handle);
            if (!fflush($handle)) {
                throw new StorageUnavailableException('The data could not be flushed.');
            }
            if (function_exists('fsync') && !@fsync($handle)) {
                throw new StorageUnavailableException('The data could not be synchronized to disk.');
            }
            fclose($handle);
            $closed = true;
            if (DIRECTORY_SEPARATOR !== '\\' && !@chmod($temporary, $this->fileMode)) {
                throw new AccessDeniedException('The file permissions could not be set.');
            }
            $this->assertParentUnchanged($parent);

            if (!$options->overwrite) {
                if (!@link($temporary, $target)) {
                    clearstatcache(true, $target);
                    if (file_exists($target) || is_link($target)) {
                        throw new FileAlreadyExistsException('The destination already exists.');
                    }
                    throw new UnsupportedOperationException('The filesystem does not support the hard links needed for an atomic no-overwrite write.');
                }

                return;
            }
            $this->renameWithRetry($temporary, $target);
        } catch (StorageException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new StorageUnavailableException('The file could not be written.', 0, $failure);
        } finally {
            if (!$closed && is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function renameWithRetry(string $from, string $to): void
    {
        for ($attempt = 0; $attempt < self::RENAME_ATTEMPTS; ++$attempt) {
            if (@rename($from, $to)) {
                return;
            }
            usleep(5_000 * ($attempt + 1));
            clearstatcache(true, $to);
        }
        throw $this->failure($to, 'The file could not be published atomically.');
    }

    /** Only a regular, non-link file (or nothing) may be replaced. */
    private function assertTargetReplaceable(string $target): void
    {
        clearstatcache(true, $target);
        $stat = @lstat($target);
        if ($stat === false) {
            return;
        }
        if (is_link($target) || ($stat['mode'] & 0170000) !== 0100000) {
            throw new AccessDeniedException('The destination is not a regular file.');
        }
    }

    /** Verifies every directory component, creating missing ones when `$create`. Returns the absolute parent. */
    private function prepareParent(StoragePath $path, bool $create): string
    {
        $segments = $path->segments();
        array_pop($segments);
        $current = $this->root;
        foreach ($segments as $segment) {
            $current .= DIRECTORY_SEPARATOR . $segment;
            clearstatcache(true, $current);
            if (!@lstat($current)) {
                if (!$create) {
                    throw new FileNotFoundException('The file does not exist.');
                }
                if (!@mkdir($current, $this->directoryMode) && !is_dir($current)) {
                    throw $this->failure($current, 'A directory could not be created.');
                }
                if (DIRECTORY_SEPARATOR !== '\\') {
                    @chmod($current, $this->directoryMode);
                }
            }
            if (!self::isPlainDirectory($current)) {
                throw new AccessDeniedException('A path component is a link, junction or not a directory.');
            }
        }
        $real = realpath($current);
        if ($real === false || !$this->isInsideRoot($real)) {
            throw new AccessDeniedException('The path resolves outside the storage root.');
        }

        return $current;
    }

    private function assertParentUnchanged(string $parent): void
    {
        $real = realpath($parent);
        if ($real === false || !$this->isInsideRoot($real) || !self::isPlainDirectory($parent)
            || !self::isPlainDirectory($this->root)
        ) {
            throw new AccessDeniedException('The destination directory changed during the write.');
        }
    }

    /** Returns the absolute path of an existing regular file, or throws FileNotFoundException/AccessDeniedException. */
    private function locateExisting(StoragePath $path): string
    {
        $parent = $this->prepareParent($path, false);
        $absolute = $parent . DIRECTORY_SEPARATOR . $path->name();
        clearstatcache(true, $absolute);
        $stat = @lstat($absolute);
        if ($stat === false) {
            throw new FileNotFoundException('The file does not exist.');
        }
        if (is_link($absolute) || ($stat['mode'] & 0170000) !== 0100000) {
            throw new AccessDeniedException('The path is a link or not a regular file.');
        }
        $real = realpath($absolute);
        if ($real === false || !$this->isInsideRoot($real)) {
            throw new AccessDeniedException('The path resolves outside the storage root.');
        }

        return $absolute;
    }

    private function locateDirectory(StoragePath $prefix): ?string
    {
        $current = $this->root;
        foreach ($prefix->segments() as $segment) {
            $current .= DIRECTORY_SEPARATOR . $segment;
            clearstatcache(true, $current);
            if (@lstat($current) === false) {
                return null;
            }
            if (!self::isPlainDirectory($current)) {
                throw new AccessDeniedException('A path component is a link, junction or not a directory.');
            }
        }

        return $current;
    }

    /**
     * Depth-first, byte-ordered traversal that yields keys in the same order as a flat sort of the full keys.
     *
     * @param list<array{key: string, directory: bool, size: int, mtime: int}> $entries
     */
    private function collect(string $directory, string $relativePrefix, ListOptions $options, array &$entries, int $want): void
    {
        $names = @scandir($directory, SCANDIR_SORT_NONE);
        if ($names === false) {
            throw $this->failure($directory, 'A directory could not be listed.');
        }
        $items = [];
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || !self::isListableName($name)) {
                continue;
            }
            $absolute = $directory . DIRECTORY_SEPARATOR . $name;
            $stat = @lstat($absolute);
            if ($stat === false || is_link($absolute)) {
                continue;
            }
            $type = $stat['mode'] & 0170000;
            if ($type === 0040000) {
                $items[] = ['sort' => $name . '/', 'name' => $name, 'dir' => true, 'abs' => $absolute, 'size' => 0, 'mtime' => 0];
            } elseif ($type === 0100000) {
                $items[] = ['sort' => $name, 'name' => $name, 'dir' => false, 'abs' => $absolute, 'size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime']];
            }
        }
        usort($items, static fn (array $a, array $b): int => strcmp($a['sort'], $b['sort']));

        $cursor = $options->cursor;
        foreach ($items as $item) {
            if (count($entries) >= $want) {
                return;
            }
            $key = $relativePrefix . $item['sort'];
            if ($item['dir']) {
                if (!$options->recursive) {
                    if ($cursor === null || $key > $cursor) {
                        $entries[] = ['key' => $key, 'directory' => true, 'size' => 0, 'mtime' => 0];
                    }
                    continue;
                }
                if ($cursor !== null && $key < $cursor && !str_starts_with($cursor, $key)) {
                    continue;
                }
                $this->collect($item['abs'], $key, $options, $entries, $want);
                continue;
            }
            if ($cursor !== null && $key <= $cursor) {
                continue;
            }
            $entries[] = ['key' => $key, 'directory' => false, 'size' => $item['size'], 'mtime' => $item['mtime']];
        }
    }

    /** Names foreign tools created that this package could never address (bad characters, temp files) are not listed. */
    private static function isListableName(string $name): bool
    {
        try {
            StoragePath::of($name);
        } catch (InvalidPathException) {
            return false;
        }

        return true;
    }

    private function purge(string $directory, int $olderThan, int $depth): int
    {
        if ($depth > 64) {
            return 0;
        }
        $names = @scandir($directory, SCANDIR_SORT_NONE);
        if ($names === false) {
            return 0;
        }
        $removed = 0;
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $absolute = $directory . DIRECTORY_SEPARATOR . $name;
            $stat = @lstat($absolute);
            if ($stat === false || is_link($absolute)) {
                continue;
            }
            $type = $stat['mode'] & 0170000;
            if ($type === 0040000) {
                $removed += $this->purge($absolute, $olderThan, $depth + 1);
            } elseif ($type === 0100000 && str_starts_with($name, StoragePath::TEMPORARY_PREFIX)
                && str_ends_with($name, '.tmp') && (int) $stat['mtime'] < $olderThan && @unlink($absolute)
            ) {
                ++$removed;
            }
        }

        return $removed;
    }

    private function failure(string $absolute, string $message): StorageException
    {
        clearstatcache(true, $absolute);
        if (!file_exists($absolute) && !is_link($absolute)) {
            $parent = dirname($absolute);
            return is_dir($parent) ? new FileNotFoundException($message) : new StorageUnavailableException($message);
        }
        if (!is_readable($absolute) || !is_writable($absolute)) {
            return new AccessDeniedException($message);
        }

        return new StorageUnavailableException($message);
    }

    private function isInsideRoot(string $real): bool
    {
        $root = $this->root . DIRECTORY_SEPARATOR;
        if (DIRECTORY_SEPARATOR === '\\') {
            return strncasecmp($real . DIRECTORY_SEPARATOR, $root, strlen($root)) === 0;
        }

        return str_starts_with($real . DIRECTORY_SEPARATOR, $root);
    }

    private static function trimSeparators(string $path): string
    {
        $trimmed = rtrim($path, '/\\');

        return $trimmed === '' || str_ends_with($trimmed, ':') ? $path : $trimmed;
    }

    /** A real directory by lstat: rejects symlinks, trailing-separator tricks and NTFS junctions (lstat mode 0 in PHP). */
    private static function isPlainDirectory(string $path): bool
    {
        $trimmed = self::trimSeparators($path);
        clearstatcache(true, $trimmed);
        if ($trimmed === '' || is_link($trimmed)) {
            return false;
        }
        $stat = @lstat($trimmed);

        return is_array($stat) && ($stat['mode'] & 0170000) === 0040000;
    }

    /**
     * @param array<array-key, mixed> $left
     * @param array<array-key, mixed> $right
     */
    private static function sameFile(array $left, array $right): bool
    {
        $leftMode = $left['mode'] ?? null;
        $rightMode = $right['mode'] ?? null;
        if (!is_int($leftMode) || !is_int($rightMode)
            || ($leftMode & 0170000) !== 0100000 || ($rightMode & 0170000) !== 0100000
        ) {
            return false;
        }
        foreach (['dev', 'ino', 'size'] as $field) {
            $a = $left[$field] ?? null;
            $b = $right[$field] ?? null;
            if (is_int($a) && is_int($b) && $a !== 0 && $b !== 0 && $a !== $b) {
                return false;
            }
        }

        return true;
    }
}
