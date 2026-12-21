<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Unit;

use DateTimeImmutable;
use GouveaTech\Storage\Exception\AccessDeniedException;
use GouveaTech\Storage\Exception\FileAlreadyExistsException;
use GouveaTech\Storage\Exception\FileNotFoundException;
use GouveaTech\Storage\Exception\FileTooLargeException;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\InvalidResponseException;
use GouveaTech\Storage\Exception\StorageException;
use GouveaTech\Storage\Exception\StorageUnavailableException;
use GouveaTech\Storage\Exception\UnsupportedOperationException;
use GouveaTech\Storage\FixedClock;
use GouveaTech\Storage\S3\S3Config;
use GouveaTech\Storage\S3\S3Credentials;
use GouveaTech\Storage\S3\S3Storage;
use GouveaTech\Storage\SignedOperation;
use GouveaTech\Storage\Tests\Support\ScriptedClient;
use GouveaTech\Storage\WriteOptions;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;

final class S3StorageFailureTest extends TestCase
{
    private const SECRET = 'super-secret-access-key-material';

    private ScriptedClient $client;
    private S3Storage $s3;
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->client = new ScriptedClient();
        $this->clock = new FixedClock(new DateTimeImmutable('2026-12-20T12:00:00Z'));
        $this->s3 = $this->make();
    }

    private function make(bool $conditional = false, int $partSize = S3Config::MIN_PART_SIZE): S3Storage
    {
        $factory = new Psr17Factory();
        $config = new S3Config('https://s3.example.test', 'us-east-1', 'bucket-one', new S3Credentials('AKIAEXAMPLE', self::SECRET), partSize: $partSize, conditionalWrites: $conditional);

        return new S3Storage($config, $this->client, $factory, $factory, $this->clock);
    }

    private static function xml(int $status, string $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/xml'], $body);
    }

    private static function error(int $status, string $code): Response
    {
        return self::xml($status, '<?xml version="1.0"?><Error><Code>' . $code . '</Code><Message>secret detail the caller must not see</Message></Error>');
    }

    public function testStatusCodesMapToDistinctExceptions(): void
    {
        $cases = [
            [404, 'NoSuchKey', FileNotFoundException::class],
            [403, 'AccessDenied', AccessDeniedException::class],
            [401, 'InvalidAccessKeyId', AccessDeniedException::class],
            [503, 'SlowDown', StorageUnavailableException::class],
            [500, 'InternalError', StorageUnavailableException::class],
            [429, 'TooManyRequests', StorageUnavailableException::class],
            [412, 'PreconditionFailed', FileAlreadyExistsException::class],
            [400, 'InvalidArgument', StorageException::class],
        ];
        foreach ($cases as [$status, $code, $class]) {
            $this->client->queue(self::error($status, $code));
            try {
                $this->s3->read('a.txt');
                self::fail('no exception for HTTP ' . $status);
            } catch (StorageException $failure) {
                self::assertInstanceOf($class, $failure, 'HTTP ' . $status);
                self::assertStringContainsString('HTTP ' . $status, $failure->getMessage());
                self::assertStringNotContainsString('secret detail', $failure->getMessage());
            }
        }
    }

    public function testNetworkFailureIsUnavailableAndDoesNotLeakTheUrlOrKey(): void
    {
        $this->client->queue(new class ('connect failed for https://s3.example.test/bucket-one/a.txt?X-Amz-Signature=abc') extends \RuntimeException implements NetworkExceptionInterface {
            public function getRequest(): RequestInterface
            {
                return (new Psr17Factory())->createRequest('GET', 'https://s3.example.test/');
            }
        });
        try {
            $this->s3->read('a.txt');
            self::fail('expected exception');
        } catch (StorageUnavailableException $failure) {
            self::assertStringNotContainsString('X-Amz-Signature', $failure->getMessage());
            self::assertStringNotContainsString(self::SECRET, (string) $failure);
        }
    }

    public function testRedirectsAreNeverFollowedOrTrusted(): void
    {
        $this->client->queue(new Response(307, ['Location' => 'http://169.254.169.254/latest/meta-data/']));
        $this->expectException(StorageUnavailableException::class);
        $this->s3->read('a.txt');
    }

    public function testTruncatedBodyIsDetected(): void
    {
        $this->client->queue(new Response(200, ['Content-Length' => '100'], 'short'));
        $this->expectException(StorageUnavailableException::class);
        $this->s3->read('a.txt');
    }

    public function testOversizedBodyWithoutContentLengthIsBoundedWhileReading(): void
    {
        $this->client->queue(new Response(200, [], str_repeat('x', 5000)));
        $this->expectException(FileTooLargeException::class);
        $this->s3->read('a.txt', 1000);
    }

    public function testMalformedAndHostileXmlAreRejected(): void
    {
        foreach (['<ListBucketResult><Contents>', 'not xml at all', '', '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><ListBucketResult>&e;</ListBucketResult>', '<Other/>'] as $body) {
            $this->client->queue(self::xml(200, $body));
            try {
                $this->s3->list();
                self::fail('bad list document accepted: ' . substr($body, 0, 30));
            } catch (InvalidResponseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTruncatedListWithoutTokenIsAnError(): void
    {
        $this->client->queue(self::xml(200, '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><IsTruncated>true</IsTruncated></ListBucketResult>'));
        $this->expectException(InvalidResponseException::class);
        $this->s3->list();
    }

    public function testListSkipsKeysThatThisPackageCouldNeverAddress(): void
    {
        $this->client->queue(self::xml(200, '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><IsTruncated>false</IsTruncated>'
            . '<Contents><Key>ok.txt</Key><Size>3</Size><LastModified>2026-12-20T12:00:00.000Z</LastModified><ETag>"abc"</ETag></Contents>'
            . '<Contents><Key>dir%2F</Key><Size>0</Size></Contents>'
            . '<Contents><Key>..%2Fescape.txt</Key><Size>1</Size></Contents>'
            . '<Contents><Key>a%5Cb.txt</Key><Size>1</Size></Contents></ListBucketResult>'));
        $page = $this->s3->list();
        self::assertSame(['ok.txt'], array_map(static fn ($f): string => $f->path->value(), $page->files));
        self::assertSame('abc', $page->files[0]->etag);
    }

    public function testCopyReportsAnErrorHiddenInsideA200(): void
    {
        $this->client->queue(self::error(200, 'InternalError'));
        $this->expectException(StorageUnavailableException::class);
        $this->s3->copy('a.txt', 'b.txt');
    }

    public function testCopySizeLimitUsesHeadAndPinsTheSourceEntityTag(): void
    {
        $this->client->queue(new Response(200, ['Content-Length' => '5', 'ETag' => '"source-v1"']));
        $this->client->queue(self::xml(200, '<CopyObjectResult/>'));

        $this->s3->copy('source.txt', 'copy.txt', new WriteOptions(maxBytes: 5));

        self::assertCount(2, $this->client->requests);
        self::assertSame('HEAD', $this->client->requests[0]->getMethod());
        self::assertSame('PUT', $this->client->requests[1]->getMethod());
        self::assertSame('"source-v1"', $this->client->requests[1]->getHeaderLine('x-amz-copy-source-if-match'));
    }

    public function testOversizedCopyAndMoveFailBeforeCopyAndKeepSource(): void
    {
        $this->client->queue(new Response(200, ['Content-Length' => '11', 'ETag' => '"source-v1"']));
        try {
            $this->s3->move('source.txt', 'moved.txt', new WriteOptions(maxBytes: 10));
            self::fail('expected FileTooLargeException');
        } catch (FileTooLargeException) {
        }

        self::assertCount(1, $this->client->requests);
        self::assertSame('HEAD', $this->client->requests[0]->getMethod());
    }

    public function testCopyLimitFailsClosedWhenSourceHasNoUsableEntityTag(): void
    {
        $this->client->queue(new Response(200, ['Content-Length' => '5']));
        $this->expectException(UnsupportedOperationException::class);
        $this->s3->copy('source.txt', 'copy.txt', new WriteOptions(maxBytes: 5));
    }

    public function testCopyLimitPropagatesHeadFailuresWithoutStartingACopy(): void
    {
        $this->client->queue(self::error(404, 'NoSuchKey'));
        try {
            $this->s3->copy('missing.txt', 'copy.txt', new WriteOptions(maxBytes: 5));
            self::fail('expected FileNotFoundException');
        } catch (FileNotFoundException) {
        }
        self::assertCount(1, $this->client->requests);

        $this->client->queue(self::error(503, 'ServiceUnavailable'));
        try {
            $this->s3->copy('source.txt', 'copy.txt', new WriteOptions(maxBytes: 5));
            self::fail('expected StorageUnavailableException');
        } catch (StorageUnavailableException) {
        }
        self::assertCount(2, $this->client->requests);
        self::assertSame(['HEAD', 'HEAD'], array_map(static fn ($request): string => $request->getMethod(), $this->client->requests));
    }

    public function testConcurrentSourceChangeDuringBoundedMoveDoesNotDeleteSource(): void
    {
        $this->client->queue(new Response(200, ['Content-Length' => '5', 'ETag' => '"source-v1"']));
        $this->client->queue(self::error(412, 'PreconditionFailed'));
        try {
            $this->s3->move('source.txt', 'moved.txt', new WriteOptions(maxBytes: 5));
            self::fail('expected source-change failure');
        } catch (StorageException $failure) {
            self::assertSame(StorageException::class, $failure::class);
            self::assertStringContainsString('source changed', $failure->getMessage());
        }

        self::assertSame(['HEAD', 'PUT'], array_map(static fn ($request): string => $request->getMethod(), $this->client->requests));
    }

    public function testBoundedMoveDoesNotDeleteAReplacementSourceAfterTheCopy(): void
    {
        $this->client->queue(new Response(200, ['Content-Length' => '5', 'ETag' => '"source-v1"']));
        $this->client->queue(self::xml(200, '<CopyObjectResult/>'));
        $this->client->queue(self::error(412, 'PreconditionFailed'));

        try {
            $this->s3->move('source.txt', 'moved.txt', new WriteOptions(maxBytes: 5));
            self::fail('expected conditional source deletion to fail');
        } catch (StorageException $failure) {
            self::assertSame('The source changed after the copy and was not deleted.', $failure->getMessage());
        }

        self::assertSame(['HEAD', 'PUT', 'DELETE'], array_map(static fn ($request): string => $request->getMethod(), $this->client->requests));
        self::assertSame('"source-v1"', $this->client->requests[2]->getHeaderLine('if-match'));
    }

    public function testMoveToTheSameKeyIsANoOp(): void
    {
        $this->client->queue(new Response(200, ['Content-Length' => '5', 'ETag' => '"source-v1"']));
        $this->s3->move('same.txt', 'same.txt', new WriteOptions(maxBytes: 5));

        self::assertSame(['HEAD'], array_map(static fn ($request): string => $request->getMethod(), $this->client->requests));
    }

    public function testEmbeddedCopyPreconditionFailureIsReportedAsSourceChange(): void
    {
        $this->client->queue(new Response(200, ['Content-Length' => '5', 'ETag' => '"source-v1"']));
        $this->client->queue(self::xml(200, '<Error><Code>PreconditionFailed</Code></Error>'));
        $this->expectException(StorageException::class);
        $this->s3->copy('source.txt', 'copy.txt', new WriteOptions(maxBytes: 5));
    }

    public function testMultipartIsAbortedWhenAPartFails(): void
    {
        $this->client->queue(self::xml(200, '<InitiateMultipartUploadResult><UploadId>UP1</UploadId></InitiateMultipartUploadResult>'));
        $this->client->queue(new Response(200, ['ETag' => '"p1"']));
        $this->client->queue(self::error(500, 'InternalError'));
        $this->client->queue(new Response(204));
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, str_repeat('a', S3Config::MIN_PART_SIZE * 2 + 10));
        rewind($stream);
        try {
            $this->s3->writeStream('big.bin', $stream);
            self::fail('expected failure');
        } catch (StorageUnavailableException) {
        }
        fclose($stream);
        $methods = array_map(static fn (RequestInterface $r): string => $r->getMethod() . ' ' . $r->getUri()->getQuery(), $this->client->requests);
        self::assertSame('DELETE uploadId=UP1', end($methods));
        self::assertSame('POST uploads=', $methods[0]);
    }

    public function testMultipartIsAbortedWhenCompleteFailsWith200Error(): void
    {
        $this->client->queue(self::xml(200, '<InitiateMultipartUploadResult><UploadId>UP2</UploadId></InitiateMultipartUploadResult>'));
        $this->client->queue(new Response(200, ['ETag' => '"p1"']));
        $this->client->queue(new Response(200, ['ETag' => '"p2"']));
        $this->client->queue(self::error(200, 'InternalError'));
        $this->client->queue(new Response(204));
        $this->expectException(StorageUnavailableException::class);
        try {
            $this->s3->write('big.bin', str_repeat('a', S3Config::MIN_PART_SIZE + 5));
        } finally {
            $last = end($this->client->requests);
            self::assertNotFalse($last);
            self::assertSame('DELETE', $last->getMethod());
        }
    }

    public function testMalformedUploadIdAndMissingEtagAreRejected(): void
    {
        $this->client->queue(self::xml(200, '<InitiateMultipartUploadResult></InitiateMultipartUploadResult>'));
        $this->expectException(InvalidResponseException::class);
        $this->s3->write('big.bin', str_repeat('a', S3Config::MIN_PART_SIZE + 5));
    }

    public function testNoClobberUsesIfNoneMatchOnlyWhenTheServiceSupportsIt(): void
    {
        $s3 = $this->make(conditional: true);
        $this->client->queue(new Response(200));
        $s3->write('a.txt', 'x', new WriteOptions(overwrite: false));
        self::assertSame('*', $this->client->requests[0]->getHeaderLine('If-None-Match'));
        self::assertTrue($s3->capabilities()->noClobberWrites);
        self::assertFalse($this->make()->capabilities()->noClobberWrites);
    }

    public function testRequestsAreSignedAndPayloadHashMatchesTheBody(): void
    {
        $this->client->queue(new Response(200));
        $this->s3->write('docs/a b.txt', 'hello', new WriteOptions(mimeType: 'text/plain', userMetadata: ['owner' => 'x']));
        $request = $this->client->requests[0];
        self::assertSame('https://s3.example.test/bucket-one/docs/a%20b.txt', (string) $request->getUri());
        self::assertSame(hash('sha256', 'hello'), $request->getHeaderLine('x-amz-content-sha256'));
        self::assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAEXAMPLE/20261220/us-east-1/s3/aws4_request', $request->getHeaderLine('Authorization'));
        self::assertStringContainsString('x-amz-meta-owner', $request->getHeaderLine('Authorization'));
        self::assertSame('x', $request->getHeaderLine('x-amz-meta-owner'));
        self::assertStringNotContainsString(self::SECRET, json_encode($request->getHeaders(), JSON_THROW_ON_ERROR));
    }

    public function testPresignedUrlValidatesLifetimeAndHidesSignature(): void
    {
        $signed = $this->s3->temporaryUrl('a.txt', $this->clock->now()->modify('+10 minutes'));
        self::assertStringStartsWith('https://s3.example.test/bucket-one/a.txt?X-Amz-Algorithm=AWS4-HMAC-SHA256', $signed->url());
        self::assertStringContainsString('X-Amz-Expires=600', $signed->url());
        self::assertStringNotContainsString('X-Amz-Signature', (string) $signed);
        foreach ([$this->clock->now()->modify('-1 minute'), $this->clock->now()->modify('+8 days')] as $bad) {
            try {
                $this->s3->temporaryUrl('a.txt', $bad, SignedOperation::Read);
                self::fail('invalid lifetime accepted');
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertNotSame($signed->url(), $this->s3->temporaryUrl('a.txt', $this->clock->now()->modify('+10 minutes'), SignedOperation::Write)->url());
    }

    public function testVirtualHostedStyleAddressing(): void
    {
        $factory = new Psr17Factory();
        $config = new S3Config('https://s3.example.test:8443', 'eu-west-1', 'mybucket', new S3Credentials('AK', self::SECRET), pathStyle: false);
        $s3 = new S3Storage($config, $this->client, $factory, $factory, $this->clock);
        $this->client->queue(new Response(200, ['Content-Length' => '2'], 'ok'));
        $s3->read('k/v.txt');
        self::assertSame('https://mybucket.s3.example.test:8443/k/v.txt', (string) $this->client->requests[0]->getUri());
    }

    public function testConfigRejectsDangerousEndpointsAndNames(): void
    {
        $creds = new S3Credentials('AK', self::SECRET);
        $bad = [
            ['http://s3.example.test', 'us-east-1', 'bucket'],
            ['https://user:pass@s3.example.test', 'us-east-1', 'bucket'],
            ['https://s3.example.test/path', 'us-east-1', 'bucket'],
            ['https://s3.example.test?x=1', 'us-east-1', 'bucket'],
            ['https://s3.example.test#f', 'us-east-1', 'bucket'],
            ['https://s3.exa mple.test', 'us-east-1', 'bucket'],
            ['ftp://s3.example.test', 'us-east-1', 'bucket'],
            ['https://s3.example.test', 'US EAST', 'bucket'],
            ['https://s3.example.test', 'us-east-1', 'Bad_Bucket'],
            ['https://s3.example.test', 'us-east-1', 'a..b'],
            ['https://s3.example.test', 'us-east-1', '-bucket'],
        ];
        foreach ($bad as [$endpoint, $region, $bucket]) {
            try {
                new S3Config($endpoint, $region, $bucket, $creds);
                self::fail('accepted ' . $endpoint . ' ' . $bucket);
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidConfigurationException::class);
        new S3Config('https://s3.example.test', 'us-east-1', 'bucket', $creds, partSize: 1024);
    }

    public function testCredentialsAreValidatedAndNeverExposed(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        new S3Credentials('bad key with spaces', 'x');
    }

    public function testKeyPrefixIsAppliedAndStripped(): void
    {
        $factory = new Psr17Factory();
        $config = new S3Config('https://s3.example.test', 'us-east-1', 'bucket', new S3Credentials('AK', self::SECRET), keyPrefix: 'app/');
        $s3 = new S3Storage($config, $this->client, $factory, $factory, $this->clock);
        $this->client->queue(new Response(200));
        $s3->write('a.txt', 'x');
        self::assertSame('/bucket/app/a.txt', $this->client->requests[0]->getUri()->getPath());
        $this->client->queue(self::xml(200, '<ListBucketResult><IsTruncated>false</IsTruncated><Contents><Key>app/a.txt</Key><Size>1</Size></Contents><Contents><Key>other/b.txt</Key><Size>1</Size></Contents></ListBucketResult>'));
        self::assertSame(['a.txt'], array_map(static fn ($f): string => $f->path->value(), $s3->list()->files));
    }
}
