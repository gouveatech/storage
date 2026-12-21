<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Unit;

use DateTimeImmutable;
use GouveaTech\Storage\S3\S3Credentials;
use GouveaTech\Storage\S3\SigV4Signer;
use PHPUnit\Framework\TestCase;

/** Vectors from "Signature Calculations for the Authorization Header" and "Authenticating Requests: Query Parameters". */
final class SigV4SignerTest extends TestCase
{
    private SigV4Signer $signer;
    private DateTimeImmutable $time;

    protected function setUp(): void
    {
        $this->signer = new SigV4Signer(new S3Credentials('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'), 'us-east-1');
        $this->time = new DateTimeImmutable('2013-05-24T00:00:00Z');
    }

    /** @param array<string, string> $headers */
    private function signatureOf(array $headers): string
    {
        $position = strrpos($headers['authorization'], 'Signature=');
        self::assertNotFalse($position);

        return substr($headers['authorization'], $position + 10);
    }

    public function testGetObjectWithRange(): void
    {
        $headers = $this->signer->signRequest('GET', '/test.txt', [], [
            'host' => 'examplebucket.s3.amazonaws.com',
            'range' => 'bytes=0-9',
        ], SigV4Signer::EMPTY_PAYLOAD_HASH, $this->time);
        self::assertSame('f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $this->signatureOf($headers));
        self::assertStringContainsString('SignedHeaders=host;range;x-amz-content-sha256;x-amz-date', $headers['authorization']);
    }

    public function testPutObject(): void
    {
        $headers = $this->signer->signRequest('PUT', '/test%24file.text', [], [
            'host' => 'examplebucket.s3.amazonaws.com',
            'date' => 'Fri, 24 May 2013 00:00:00 GMT',
            'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
        ], '44ce7dd67c959e0d3524ffac1771dfbba87d2b6b4b4e99e42034a8b803f8b072', $this->time);
        self::assertSame('98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $this->signatureOf($headers));
    }

    public function testGetBucketLifecycle(): void
    {
        $headers = $this->signer->signRequest('GET', '/', ['lifecycle' => ''], [
            'host' => 'examplebucket.s3.amazonaws.com',
        ], SigV4Signer::EMPTY_PAYLOAD_HASH, $this->time);
        self::assertSame('fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543', $this->signatureOf($headers));
    }

    public function testListObjects(): void
    {
        $headers = $this->signer->signRequest('GET', '/', ['max-keys' => '2', 'prefix' => 'J'], [
            'host' => 'examplebucket.s3.amazonaws.com',
        ], SigV4Signer::EMPTY_PAYLOAD_HASH, $this->time);
        self::assertSame('34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $this->signatureOf($headers));
    }

    public function testPresignedGetObject(): void
    {
        $query = $this->signer->presignQuery('GET', 'examplebucket.s3.amazonaws.com', '/test.txt', [], 86400, $this->time);
        self::assertStringEndsWith('X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', $query);
        self::assertStringContainsString('X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request', $query);
    }

    public function testQueryCanonicalizationSortsAndEncodesStrictly(): void
    {
        self::assertSame('a=1&b%20c=d', SigV4Signer::canonicalQuery(['b c' => 'd', 'a' => '1']));
        self::assertSame('a=2&a=1'.'', SigV4Signer::canonicalQuery(['a' => '2']) . '&a=1');
        self::assertSame('k=%2B%3D%26%2F', SigV4Signer::canonicalQuery(['k' => '+=&/']));
        self::assertSame('k=~-._', SigV4Signer::canonicalQuery(['k' => '~-._']));
        self::assertSame('k=%C3%A9', SigV4Signer::canonicalQuery(['k' => chr(0xC3) . chr(0xA9)]));
    }

    public function testSessionTokenIsSignedAndCredentialsStayHidden(): void
    {
        $creds = new S3Credentials('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'token123');
        $headers = (new SigV4Signer($creds, 'us-east-1'))->signRequest('GET', '/', [], ['host' => 'h.test'], SigV4Signer::EMPTY_PAYLOAD_HASH, $this->time);
        self::assertSame('token123', $headers['x-amz-security-token']);
        self::assertStringContainsString('x-amz-security-token', $headers['authorization']);
        self::assertStringNotContainsString('wJalrXUtnFEMI', print_r($creds, true));
        self::assertStringNotContainsString('wJalrXUtnFEMI', var_export($creds, true));
        self::assertStringNotContainsString('token123', var_export($creds, true));
        ob_start();
        var_dump($creds);
        $debugDump = (string) ob_get_clean();
        self::assertStringNotContainsString('wJalrXUtnFEMI', $debugDump);
        self::assertStringNotContainsString('token123', $debugDump);
        $this->expectException(\LogicException::class);
        serialize($creds);
    }

    public function testDirectVarExportWithSyntheticCredentialsDoesNotExposeSecretMaterial(): void
    {
        $credentials = new S3Credentials('SYNTHETIC-AK-ID', 'SYNTHETIC-SECRET-MATERIAL', 'SYNTHETIC-SESSION-TOKEN');
        $export = var_export($credentials, true);

        self::assertStringNotContainsString('SYNTHETIC-SECRET-MATERIAL', $export);
        self::assertStringNotContainsString('SYNTHETIC-SESSION-TOKEN', $export);
        self::assertStringContainsString('SYNTHETIC-AK-ID', $export);
    }
}
