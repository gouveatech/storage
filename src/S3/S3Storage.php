<?php
declare(strict_types=1);

namespace GouveaTech\Storage\S3;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use GouveaTech\Storage\Capabilities;
use GouveaTech\Storage\Clock;
use GouveaTech\Storage\Exception\AccessDeniedException;
use GouveaTech\Storage\Exception\FileAlreadyExistsException;
use GouveaTech\Storage\Exception\FileNotFoundException;
use GouveaTech\Storage\Exception\FileTooLargeException;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\InvalidPathException;
use GouveaTech\Storage\Exception\InvalidResponseException;
use GouveaTech\Storage\Exception\StorageException;
use GouveaTech\Storage\Exception\StorageUnavailableException;
use GouveaTech\Storage\Exception\UnsupportedOperationException;
use GouveaTech\Storage\FileMetadata;
use GouveaTech\Storage\Internal\Streams;
use GouveaTech\Storage\ListOptions;
use GouveaTech\Storage\ListPage;
use GouveaTech\Storage\SignedOperation;
use GouveaTech\Storage\SignedUrl;
use GouveaTech\Storage\StorageInterface;
use GouveaTech\Storage\StoragePath;
use GouveaTech\Storage\SystemClock;
use GouveaTech\Storage\TemporaryUrlInterface;
use GouveaTech\Storage\WriteOptions;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SimpleXMLElement;
use Throwable;

/**
 * Driver for any S3-compatible service, built on PSR-18/PSR-17 and AWS Signature Version 4 (no AWS SDK).
 *
 * Differences from the local driver (see docs/S3.md): object writes are atomic per object, but `move()` is copy plus
 * delete, `overwrite: false` is only atomic when the service honours `If-None-Match` (`conditionalWrites`),
 * directories do not exist (listings derive them from key prefixes), and user metadata is stored. Every payload is
 * hashed and signed (`x-amz-content-sha256`); a write buffers at most one part in memory.
 */
final class S3Storage implements StorageInterface, TemporaryUrlInterface
{
    private const MAX_PRESIGN_SECONDS = 604800;
    private const MAX_ERROR_BYTES = 65536;
    private const MAX_XML_BYTES = 16777216;

    private readonly SigV4Signer $signer;

    public function __construct(
        private readonly S3Config $config,
        private readonly ClientInterface $client,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
        private readonly Clock $clock = new SystemClock(),
    ) {
        if (!extension_loaded('simplexml')) {
            throw new InvalidConfigurationException('The S3 driver requires ext-simplexml.');
        }
        $this->signer = new SigV4Signer($config->credentials, $config->region);
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            atomicWrites: true,
            atomicMove: false,
            noClobberWrites: $this->config->conditionalWrites,
            userMetadata: true,
            temporaryUrls: true,
            serverSideCopy: true,
        );
    }

    public function write(StoragePath|string $path, string $contents, ?WriteOptions $options = null): void
    {
        $options ??= new WriteOptions();
        if ($options->maxBytes !== null && strlen($contents) > $options->maxBytes) {
            throw new FileTooLargeException('The content exceeds the configured maximum size.');
        }
        $key = $this->key($path);
        if (strlen($contents) > $this->config->partSize) {
            $this->uploadBuffered($key, $contents, $options);

            return;
        }
        $this->putObject($key, $contents, $options);
    }

    public function writeStream(StoragePath|string $path, $stream, ?WriteOptions $options = null): void
    {
        Streams::assertReadable($stream);
        $options ??= new WriteOptions();
        $key = $this->key($path);
        $limit = $options->maxBytes;
        $total = 0;

        $first = $this->readPart($stream, $total, $limit);
        if (feof($stream) || $first === '' || strlen($first) < $this->config->partSize) {
            $this->putObject($key, $first, $options);

            return;
        }

        $this->preflightOverwrite($key, $options);
        $uploadId = $this->createMultipart($key, $options);
        $parts = [];
        try {
            $number = 1;
            $buffer = $first;
            while (true) {
                if ($number > S3Config::MAX_PARTS) {
                    throw new FileTooLargeException('The object needs more than 10000 parts; raise the part size.');
                }
                $parts[] = ['number' => $number, 'etag' => $this->uploadPart($key, $uploadId, $number, $buffer)];
                $number++;
                if (feof($stream)) {
                    break;
                }
                $buffer = $this->readPart($stream, $total, $limit);
                if ($buffer === '') {
                    break;
                }
            }
            $this->completeMultipart($key, $uploadId, $parts);
        } catch (Throwable $failure) {
            $this->abortMultipart($key, $uploadId);

            throw $failure;
        }
    }

    public function read(StoragePath|string $path, ?int $maxBytes = null): string
    {
        $maxBytes ??= 16777216;
        $response = $this->send('GET', $this->key($path), [], [], '');
        $this->expectSuccess($response, [200]);
        $length = $response->getHeaderLine('Content-Length');
        if ($length !== '' && ctype_digit($length) && (int) $length > $maxBytes) {
            throw new FileTooLargeException('The object is larger than the read limit.');
        }

        return $this->bounded($response, $maxBytes);
    }

    public function readStream(StoragePath|string $path)
    {
        $response = $this->send('GET', $this->key($path), [], [], '');
        $this->expectSuccess($response, [200]);
        $target = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($target === false) {
            throw new StorageUnavailableException('A temporary stream could not be created.');
        }
        try {
            $body = $response->getBody();
            while (!$body->eof()) {
                $chunk = $body->read(65536);
                if ($chunk === '') {
                    break;
                }
                Streams::writeAll($target, $chunk);
            }
            rewind($target);
        } catch (Throwable $failure) {
            fclose($target);

            throw $failure instanceof StorageException ? $failure : new StorageUnavailableException('The object download failed.', 0, $failure);
        }

        return $target;
    }

    public function exists(StoragePath|string $path): bool
    {
        $response = $this->send('HEAD', $this->key($path), [], [], '');
        if ($response->getStatusCode() === 404) {
            return false;
        }
        $this->expectSuccess($response, [200]);

        return true;
    }

    public function delete(StoragePath|string $path): void
    {
        $response = $this->send('DELETE', $this->key($path), [], [], '');
        if ($response->getStatusCode() === 404) {
            return;
        }
        $this->expectSuccess($response, [200, 204]);
    }

    public function copy(StoragePath|string $source, StoragePath|string $destination, ?WriteOptions $options = null): void
    {
        $options ??= new WriteOptions();
        $this->copyObject($source, $destination, $options);
    }

    public function move(StoragePath|string $source, StoragePath|string $destination, ?WriteOptions $options = null): void
    {
        if ($this->key($source) === $this->key($destination)) {
            $this->metadata($source);

            return;
        }
        $options ??= new WriteOptions();
        $sourceEtag = $this->copyObject($source, $destination, $options);
        if ($sourceEtag !== null) {
            $this->deleteIfMatch($source, $sourceEtag);

            return;
        }
        $this->delete($source);
    }

    /** @return non-empty-string|null ETag observed before a bounded server-side copy. */
    private function copyObject(StoragePath|string $source, StoragePath|string $destination, WriteOptions $options): ?string
    {
        $from = $this->key($source);
        $to = $this->key($destination);
        $sourceEtag = null;
        if ($options->maxBytes !== null) {
            $sourceMetadata = $this->metadata($source);
            if ($sourceMetadata->size > $options->maxBytes) {
                throw new FileTooLargeException('The source object exceeds the configured copy size limit.');
            }
            $sourceEtag = $sourceMetadata->etag;
            if ($sourceEtag === null || preg_match('/\\A[\\x21\\x23-\\x7e]{1,256}\\z/D', $sourceEtag) !== 1) {
                throw new UnsupportedOperationException('A valid source ETag is required to enforce maxBytes during an S3 copy.');
            }
        }
        $this->preflightOverwrite($to, $options);
        $headers = [
            'x-amz-copy-source' => '/' . $this->config->bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $from))),
        ];
        if ($sourceEtag !== null) {
            // Pin the source entity observed by HEAD so a concurrent replacement cannot bypass maxBytes.
            $headers['x-amz-copy-source-if-match'] = '"' . $sourceEtag . '"';
        }
        if ($options->mimeType !== null || $options->userMetadata !== []) {
            $headers['x-amz-metadata-directive'] = 'REPLACE';
            if ($options->mimeType !== null) {
                $headers['content-type'] = $options->mimeType;
            }
            foreach ($options->userMetadata as $name => $value) {
                $headers['x-amz-meta-' . $name] = $value;
            }
        }
        if (!$options->overwrite && $this->config->conditionalWrites) {
            $headers['if-none-match'] = '*';
        }
        $response = $this->send('PUT', $to, [], $headers, '');
        if ($sourceEtag !== null && $response->getStatusCode() === 412) {
            $this->throwCopyPreconditionFailure($destination, $options);
        }
        $this->expectSuccess($response, [200]);
        // S3 can report a failure inside a 200 response of a copy.
        $document = $this->parseXml($this->bounded($response, self::MAX_ERROR_BYTES), true);
        if ($document !== null && $document->getName() === 'Error') {
            if ($sourceEtag !== null && $this->text($document, 'Code') === 'PreconditionFailed') {
                $this->throwCopyPreconditionFailure($destination, $options);
            }
            throw $this->errorFromXml($document, 200);
        }

        return $sourceEtag;
    }

    /** Removes only the source entity whose ETag was pinned by a successful bounded copy. */
    private function deleteIfMatch(StoragePath|string $path, string $etag): void
    {
        $response = $this->send('DELETE', $this->key($path), [], ['if-match' => '"' . $etag . '"'], '');
        if ($response->getStatusCode() === 404) {
            return;
        }
        if ($response->getStatusCode() === 412) {
            throw new StorageException('The source changed after the copy and was not deleted.');
        }
        $this->expectSuccess($response, [200, 204]);
    }

    public function list(StoragePath|string|null $prefix = null, ?ListOptions $options = null): ListPage
    {
        $logical = $prefix === null ? StoragePath::root() : ($prefix instanceof StoragePath ? $prefix : StoragePath::prefix($prefix));
        $options ??= new ListOptions();
        $keyPrefix = $this->config->keyPrefix . ($logical->isRoot() ? '' : $logical->value() . '/');

        $query = ['list-type' => '2', 'max-keys' => (string) $options->limit, 'encoding-type' => 'url'];
        if ($keyPrefix !== '') {
            $query['prefix'] = $keyPrefix;
        }
        if (!$options->recursive) {
            $query['delimiter'] = '/';
        }
        if ($options->cursor !== null) {
            $query['continuation-token'] = $options->cursor;
        }
        $response = $this->send('GET', '', $query, [], '');
        $this->expectSuccess($response, [200]);
        $xml = $this->parseXml($this->bounded($response, self::MAX_XML_BYTES), false);
        if ($xml === null || $xml->getName() !== 'ListBucketResult') {
            throw new InvalidResponseException('The list response is not a ListBucketResult document.');
        }

        $files = [];
        foreach ($xml->xpath('//*[local-name()="Contents"]') ?: [] as $item) {
            $key = $this->decodeKey($this->text($item, 'Key'));
            $logicalKey = $this->logicalKey($key);
            if ($logicalKey === null || str_ends_with($key, '/')) {
                continue;
            }
            $files[] = new FileMetadata(
                $logicalKey,
                (int) $this->text($item, 'Size'),
                $this->parseDate($this->text($item, 'LastModified')),
                null,
                trim($this->text($item, 'ETag'), '"') ?: null,
            );
        }
        $directories = [];
        foreach ($xml->xpath('//*[local-name()="CommonPrefixes"]') ?: [] as $item) {
            $key = rtrim($this->decodeKey($this->text($item, 'Prefix')), '/');
            $logicalKey = $this->logicalKey($key);
            if ($logicalKey !== null) {
                $directories[] = $logicalKey;
            }
        }
        $next = null;
        if (strtolower($this->text($xml, 'IsTruncated')) === 'true') {
            $next = $this->text($xml, 'NextContinuationToken');
            if ($next === '') {
                throw new InvalidResponseException('The list response is truncated but has no continuation token.');
            }
        }

        return new ListPage($files, $directories, $next);
    }

    public function metadata(StoragePath|string $path): FileMetadata
    {
        $logical = StoragePath::from($path);
        $response = $this->send('HEAD', $this->key($logical), [], [], '');
        $this->expectSuccess($response, [200]);
        $user = [];
        foreach ($response->getHeaders() as $name => $values) {
            if (str_starts_with(strtolower((string) $name), 'x-amz-meta-')) {
                $user[strtolower(substr((string) $name, 11))] = (string) ($values[0] ?? '');
            }
        }
        ksort($user, SORT_STRING);
        $length = $response->getHeaderLine('Content-Length');
        if ($length === '' || !ctype_digit($length)) {
            throw new InvalidResponseException('The object response has no valid Content-Length.');
        }
        $modified = $response->getHeaderLine('Last-Modified');

        return new FileMetadata(
            $logical,
            (int) $length,
            $modified === '' ? null : $this->parseDate($modified),
            $response->getHeaderLine('Content-Type') ?: null,
            trim($response->getHeaderLine('ETag'), '"') ?: null,
            $user,
        );
    }

    public function size(StoragePath|string $path): int
    {
        return $this->metadata($path)->size;
    }

    public function mimeType(StoragePath|string $path): string
    {
        return $this->metadata($path)->mimeType ?? 'application/octet-stream';
    }

    /** Pre-signed S3 URL (query authentication). The URL is a bearer credential: treat it as a secret. */
    public function temporaryUrl(
        StoragePath|string $path,
        DateTimeInterface $expiresAt,
        SignedOperation $operation = SignedOperation::Read,
    ): SignedUrl {
        $now = $this->clock->now();
        $seconds = $expiresAt->getTimestamp() - $now->getTimestamp();
        if ($seconds < 1 || $seconds > self::MAX_PRESIGN_SECONDS) {
            throw new InvalidConfigurationException('A pre-signed URL must expire within 1 second to 7 days.');
        }
        $key = $this->key($path);
        $encodedPath = $this->config->objectPath($key);
        $query = $this->signer->presignQuery(
            $operation === SignedOperation::Read ? 'GET' : 'PUT',
            $this->config->authority(),
            $encodedPath,
            [],
            $seconds,
            $now,
        );

        return new SignedUrl(
            $this->config->baseUrl() . $encodedPath . '?' . $query,
            DateTimeImmutable::createFromInterface($expiresAt),
        );
    }

    // ----- internals --------------------------------------------------------------------------------------------

    private function key(StoragePath|string $path): string
    {
        $path = StoragePath::from($path);
        if ($path->isRoot()) {
            throw new InvalidPathException('A file path is required.');
        }

        return $this->config->keyPrefix . $path->value();
    }

    private function logicalKey(string $key): ?StoragePath
    {
        $prefix = $this->config->keyPrefix;
        if ($prefix !== '' && !str_starts_with($key, $prefix)) {
            return null;
        }
        try {
            return StoragePath::of(substr($key, strlen($prefix)));
        } catch (InvalidPathException) {
            return null;
        }
    }

    private function decodeKey(string $value): string
    {
        return rawurldecode(str_replace('+', '%20', $value));
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function send(string $method, string $key, array $query, array $headers, string $body): ResponseInterface
    {
        return $this->dispatch($method, $key, $query, $headers, $body, hash('sha256', $body));
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    private function dispatch(string $method, string $key, array $query, array $headers, string $body, string $payloadHash): ResponseInterface
    {
        $encodedPath = $this->config->objectPath($key);
        $signedHeaders = ['host' => $this->config->authority()];
        foreach ($headers as $name => $value) {
            $signedHeaders[strtolower($name)] = $value;
        }
        if ($body !== '' || in_array($method, ['PUT', 'POST'], true)) {
            $signedHeaders['content-length'] = (string) strlen($body);
        }
        $final = $this->signer->signRequest($method, $encodedPath, $query, $signedHeaders, $payloadHash, $this->clock->now());

        $url = $this->config->baseUrl() . $encodedPath . ($query === [] ? '' : '?' . SigV4Signer::canonicalQuery($query));
        $request = $this->requests->createRequest($method, $url);
        foreach ($final as $name => $value) {
            if ($name !== 'host') {
                $request = $request->withHeader($name, $value);
            }
        }
        if ($body !== '') {
            $request = $request->withBody($this->streams->createStream($body));
        }

        return $this->transmit($request);
    }

    private function transmit(RequestInterface $request): ResponseInterface
    {
        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $failure) {
            // The message of a transport failure can contain the request URL; it is deliberately not forwarded.
            throw new StorageUnavailableException('The object store could not be reached.', 0, $failure);
        }
        $status = $response->getStatusCode();
        if ($status >= 300 && $status < 400) {
            throw new StorageUnavailableException('The object store answered with an unexpected redirect (HTTP ' . $status . '); check the endpoint, region and bucket.');
        }

        return $response;
    }

    /** @param list<int> $accepted */
    private function expectSuccess(ResponseInterface $response, array $accepted): void
    {
        $status = $response->getStatusCode();
        if (in_array($status, $accepted, true)) {
            return;
        }
        $document = null;
        if ($status >= 400) {
            try {
                $document = $this->parseXml($this->bounded($response, self::MAX_ERROR_BYTES), true);
            } catch (StorageException) {
                $document = null;
            }
        }

        throw $this->errorFromXml($document, $status);
    }

    private function errorFromXml(?SimpleXMLElement $document, int $status): StorageException
    {
        $code = $document !== null && $document->getName() === 'Error' ? preg_replace('/[^A-Za-z0-9]/', '', $this->text($document, 'Code')) : '';
        $suffix = ' (HTTP ' . $status . ($code !== '' && $code !== null ? ', ' . substr($code, 0, 64) : '') . ')';

        if ($status < 400) {
            // An error document inside a 2xx answer (copy, complete-multipart): classify by its S3 error code.
            $status = match ($code) {
                'NoSuchKey', 'NoSuchBucket', 'NoSuchUpload' => 404,
                'AccessDenied', 'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'ExpiredToken' => 403,
                'PreconditionFailed' => 412,
                'EntityTooLarge' => 413,
                'SlowDown', 'RequestTimeout', 'ServiceUnavailable', 'InternalError' => 503,
                default => 502,
            };
        }

        return match (true) {
            $status === 404 => new FileNotFoundException('The object does not exist' . $suffix),
            $status === 412 || ($status === 409 && $code === 'OperationAborted') => new FileAlreadyExistsException('The object already exists' . $suffix),
            $status === 401 || $status === 403 => new AccessDeniedException('The object store denied access' . $suffix),
            $status === 408 || $status === 429 || $status >= 500 => new StorageUnavailableException('The object store is unavailable' . $suffix),
            $status === 413 || $code === 'EntityTooLarge' => new FileTooLargeException('The object store rejected the size' . $suffix),
            default => new StorageException('The object store rejected the request' . $suffix),
        };
    }

    private function bounded(ResponseInterface $response, int $maxBytes): string
    {
        $body = $response->getBody();
        $data = '';
        try {
            while (!$body->eof()) {
                $chunk = $body->read(65536);
                if ($chunk === '') {
                    break;
                }
                $data .= $chunk;
                if (strlen($data) > $maxBytes) {
                    throw new FileTooLargeException('The response is larger than the allowed limit.');
                }
            }
        } catch (StorageException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new StorageUnavailableException('The response body could not be read.', 0, $failure);
        }
        $expected = $response->getHeaderLine('Content-Length');
        if ($expected !== '' && ctype_digit($expected) && $response->getStatusCode() !== 206 && strlen($data) !== (int) $expected) {
            throw new StorageUnavailableException('The response body was truncated.');
        }

        return $data;
    }

    private function parseXml(string $xml, bool $lenient): ?SimpleXMLElement
    {
        if ($xml === '') {
            if ($lenient) {
                return null;
            }
            throw new InvalidResponseException('The object store returned an empty document.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new InvalidResponseException('The object store returned a document type declaration, which is refused.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($document === false) {
            if ($lenient) {
                return null;
            }
            throw new InvalidResponseException('The object store returned malformed XML.');
        }

        return $document;
    }

    private function text(SimpleXMLElement $node, string $name): string
    {
        $found = $node->xpath('./*[local-name()="' . $name . '"]');

        return $found === false || !isset($found[0]) ? '' : trim((string) $found[0]);
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private function preflightOverwrite(string $key, WriteOptions $options): void
    {
        if ($options->overwrite || $this->config->conditionalWrites) {
            return;
        }
        // Check-then-write: not atomic. Capabilities::noClobberWrites is false for this configuration.
        $head = $this->send('HEAD', $key, [], [], '');
        if ($head->getStatusCode() === 200) {
            throw new FileAlreadyExistsException('The object already exists.');
        }
        if ($head->getStatusCode() !== 404) {
            $this->expectSuccess($head, [200]);
        }
    }

    /** Distinguishes an existing destination from a concurrent source change after an ETag-conditional copy. */
    private function throwCopyPreconditionFailure(StoragePath|string $destination, WriteOptions $options): never
    {
        if (!$options->overwrite && $this->config->conditionalWrites) {
            try {
                $this->metadata($destination);
            } catch (FileNotFoundException) {
                throw new StorageException('The source changed during the bounded copy; recheck the source before retrying.');
            }

            throw new FileAlreadyExistsException('The destination object already exists.');
        }

        throw new StorageException('The source changed during the bounded copy; recheck the source before retrying.');
    }

    /** @return array<string, string> */
    private function writeHeaders(WriteOptions $options): array
    {
        $headers = ['content-type' => $options->mimeType ?? 'application/octet-stream'];
        foreach ($options->userMetadata as $name => $value) {
            $headers['x-amz-meta-' . $name] = $value;
        }
        if (!$options->overwrite && $this->config->conditionalWrites) {
            $headers['if-none-match'] = '*';
        }

        return $headers;
    }

    private function putObject(string $key, string $contents, WriteOptions $options): void
    {
        $this->preflightOverwrite($key, $options);
        $response = $this->send('PUT', $key, [], $this->writeHeaders($options), $contents);
        $this->expectSuccess($response, [200, 201, 204]);
    }

    private function uploadBuffered(string $key, string $contents, WriteOptions $options): void
    {
        $this->preflightOverwrite($key, $options);
        $uploadId = $this->createMultipart($key, $options);
        $parts = [];
        try {
            $size = $this->config->partSize;
            $count = (int) ceil(strlen($contents) / $size);
            if ($count > S3Config::MAX_PARTS) {
                throw new FileTooLargeException('The object needs more than 10000 parts; raise the part size.');
            }
            for ($number = 1; $number <= $count; $number++) {
                $parts[] = ['number' => $number, 'etag' => $this->uploadPart($key, $uploadId, $number, substr($contents, ($number - 1) * $size, $size))];
            }
            $this->completeMultipart($key, $uploadId, $parts);
        } catch (Throwable $failure) {
            $this->abortMultipart($key, $uploadId);

            throw $failure;
        }
    }

    /** @param resource $stream */
    private function readPart($stream, int &$total, ?int $limit): string
    {
        $buffer = '';
        $size = $this->config->partSize;
        while (strlen($buffer) < $size && !feof($stream)) {
            $chunk = fread($stream, max(1, min(65536, $size - strlen($buffer))));
            if ($chunk === false) {
                throw new StorageUnavailableException('The source stream could not be read.');
            }
            if ($chunk === '') {
                if (feof($stream)) {
                    break;
                }
                continue;
            }
            $total += strlen($chunk);
            if ($limit !== null && $total > $limit) {
                throw new FileTooLargeException('The stream exceeds the configured maximum size.');
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    private function createMultipart(string $key, WriteOptions $options): string
    {
        $response = $this->send('POST', $key, ['uploads' => ''], $this->writeHeaders(new WriteOptions(true, $options->mimeType, $options->userMetadata)), '');
        $this->expectSuccess($response, [200]);
        $xml = $this->parseXml($this->bounded($response, self::MAX_ERROR_BYTES), false);
        $id = $xml === null ? '' : $this->text($xml, 'UploadId');
        if ($id === '' || strlen($id) > 1024 || preg_match('/[\x00-\x20\x7f]/', $id) === 1) {
            throw new InvalidResponseException('The multipart upload id is missing or malformed.');
        }

        return $id;
    }

    private function uploadPart(string $key, string $uploadId, int $number, string $data): string
    {
        $response = $this->send('PUT', $key, ['partNumber' => (string) $number, 'uploadId' => $uploadId], [], $data);
        $this->expectSuccess($response, [200]);
        $etag = $response->getHeaderLine('ETag');
        if ($etag === '' || strlen($etag) > 256 || preg_match('/[\x00-\x1f\x7f<>&]/', $etag) === 1) {
            throw new InvalidResponseException('The part response has no valid ETag.');
        }

        return $etag;
    }

    /** @param list<array{number: int, etag: string}> $parts */
    private function completeMultipart(string $key, string $uploadId, array $parts): void
    {
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $part) {
            $xml .= '<Part><PartNumber>' . $part['number'] . '</PartNumber><ETag>' . htmlspecialchars($part['etag'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $response = $this->send('POST', $key, ['uploadId' => $uploadId], ['content-type' => 'application/xml'], $xml);
        $this->expectSuccess($response, [200]);
        // A 200 response can still carry an error document.
        $document = $this->parseXml($this->bounded($response, self::MAX_ERROR_BYTES), false);
        if ($document !== null && $document->getName() === 'Error') {
            throw $this->errorFromXml($document, 200);
        }
    }

    private function abortMultipart(string $key, string $uploadId): void
    {
        try {
            $this->send('DELETE', $key, ['uploadId' => $uploadId], [], '');
        } catch (Throwable) {
            // The original failure is more useful than a failed cleanup; incomplete uploads can be expired by a
            // bucket lifecycle rule (documented).
        }
    }
}
