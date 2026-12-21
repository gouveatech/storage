<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Upload;

use GouveaTech\Storage\Exception\FileAlreadyExistsException;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\StorageException;
use GouveaTech\Storage\Exception\UploadRejectedException;
use GouveaTech\Storage\Internal\MimeDetector;
use GouveaTech\Storage\StorageInterface;
use GouveaTech\Storage\StoragePath;
use GouveaTech\Storage\WriteOptions;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

/**
 * Validates a PSR-7 uploaded file and stores it under a server-generated name.
 *
 * The client's file name and media type are never trusted and never used for storage: the real type comes from the
 * bytes (ext-fileinfo), the stored name is random plus an extension taken from the allow-list, and the content is
 * counted while it is copied so a lying size or an oversized stream cannot exhaust memory or disk. Files are only
 * stored, never executed or included. Passing validation does not mean the file is safe: use the scanner hook for
 * malware checks and serve user content with `Content-Disposition` and `X-Content-Type-Options: nosniff`.
 */
final class UploadHandler
{
    private const HEAD_BYTES = 262144;

    public function __construct(private readonly UploadPolicy $policy)
    {
        if (!MimeDetector::available()) {
            throw new InvalidConfigurationException('The upload handler requires ext-fileinfo to verify the real file type.');
        }
    }

    /** @throws UploadRejectedException when the file violates the policy; other StorageException subclasses for storage failures */
    public function handle(UploadedFileInterface $file, StorageInterface $storage, StoragePath|string $directory = ''): StoredUpload
    {
        $directory = StoragePath::prefix($directory instanceof StoragePath ? $directory->value() : $directory);
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new UploadRejectedException(
                $file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE ? UploadRejection::TooLarge : UploadRejection::TransportError,
            );
        }
        $declared = $file->getSize();
        if ($declared !== null && $declared > $this->policy->maxBytes) {
            throw new UploadRejectedException(UploadRejection::TooLarge);
        }

        $spool = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($spool === false) {
            throw new StorageException('A temporary stream could not be created.');
        }
        try {
            [$size, $sha256, $head] = $this->spool($file, $spool);
            if ($size === 0 && !$this->policy->allowEmpty) {
                throw new UploadRejectedException(UploadRejection::Empty);
            }
            $mime = MimeDetector::detect($head) ?? throw new UploadRejectedException(UploadRejection::TypeDetectionUnavailable);
            $extension = $this->resolveExtension($file->getClientFilename(), $mime);

            $candidate = new UploadCandidate($size, $mime, $extension, $sha256);
            $this->scan($spool, $candidate);

            rewind($spool);
            $path = $directory->join(StoragePath::of(bin2hex(random_bytes(16)) . '.' . $extension));
            $this->store($storage, $path, $spool, $mime, $size);

            return new StoredUpload($path, $size, $mime, $extension, $sha256, self::safeClientName($file->getClientFilename()));
        } finally {
            fclose($spool);
        }
    }

    /**
     * @param resource $spool
     * @return array{int, string, string} size, sha256 of the full content, leading bytes
     */
    private function spool(UploadedFileInterface $file, $spool): array
    {
        try {
            $stream = $file->getStream();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $hash = hash_init('sha256');
            $size = 0;
            $head = '';
            while (!$stream->eof()) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }
                $size += strlen($chunk);
                if ($size > $this->policy->maxBytes) {
                    throw new UploadRejectedException(UploadRejection::TooLarge);
                }
                if (strlen($head) < self::HEAD_BYTES) {
                    $head .= substr($chunk, 0, self::HEAD_BYTES - strlen($head));
                }
                hash_update($hash, $chunk);
                if (fwrite($spool, $chunk) !== strlen($chunk)) {
                    throw new StorageException('The temporary copy of the upload could not be written.');
                }
            }
        } catch (UploadRejectedException | StorageException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new UploadRejectedException(UploadRejection::Unreadable, '', $failure);
        }

        return [$size, hash_final($hash), $head];
    }

    private function resolveExtension(?string $clientName, string $mime): string
    {
        $candidates = $this->policy->extensionsFor($mime);
        if ($candidates === []) {
            throw new UploadRejectedException(UploadRejection::TypeNotAllowed);
        }
        $clientExtension = $clientName === null ? '' : strtolower(pathinfo(str_replace('\\', '/', $clientName), PATHINFO_EXTENSION));
        if ($this->policy->requireExtensionMatch) {
            if ($clientExtension === '' || !isset($this->policy->allowed[$clientExtension])) {
                throw new UploadRejectedException(UploadRejection::ExtensionNotAllowed);
            }
            if (!in_array($clientExtension, $candidates, true)) {
                throw new UploadRejectedException(UploadRejection::TypeExtensionMismatch);
            }

            return $clientExtension;
        }

        return in_array($clientExtension, $candidates, true) ? $clientExtension : $candidates[0];
    }

    /** @param resource $spool */
    private function scan($spool, UploadCandidate $candidate): void
    {
        if ($this->policy->scanner === null) {
            return;
        }
        rewind($spool);
        try {
            $verdict = $this->policy->scanner->scan($spool, $candidate);
        } catch (Throwable $failure) {
            throw new UploadRejectedException(UploadRejection::ScannerFailed, '', $failure);
        }
        if ($verdict !== ScanVerdict::Clean) {
            throw new UploadRejectedException(UploadRejection::ScannerRejected);
        }
    }

    /** @param resource $spool */
    private function store(StorageInterface $storage, StoragePath $path, $spool, string $mime, int $size): void
    {
        $options = new WriteOptions(overwrite: false, mimeType: $mime, maxBytes: $size);
        try {
            $storage->writeStream($path, $spool, $options);
        } catch (FileAlreadyExistsException $collision) {
            // 128 random bits: a collision means a broken random source or an attack, never a normal retry.
            throw new StorageException('The generated file name already exists.', 0, $collision);
        }
    }

    private static function safeClientName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $base = basename(str_replace('\\', '/', $name));
        $clean = (string) preg_replace('/[^\p{L}\p{N}._ \-]+/u', '_', $base);
        $clean = trim($clean, " .\t");

        return $clean === '' ? null : mb_substr($clean, 0, 120);
    }
}
