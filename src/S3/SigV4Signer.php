<?php
declare(strict_types=1);

namespace GouveaTech\Storage\S3;

use DateTimeImmutable;
use DateTimeZone;

/**
 * AWS Signature Version 4 for S3. Pure functions of their inputs; verified against the vectors published in the
 * AWS documentation (see tests).
 */
final class SigV4Signer
{
    public const EMPTY_PAYLOAD_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function __construct(
        private readonly S3Credentials $credentials,
        private readonly string $region,
        private readonly string $service = 's3',
    ) {
    }

    /**
     * Header-based signing. Returns every header that must be sent, including `Authorization`.
     *
     * @param array<string, string> $query unencoded query parameters
     * @param array<string, string> $headers headers to sign (name => value); `host` is required
     * @return array<string, string> headers to send (lower-case names)
     */
    public function signRequest(
        string $method,
        string $encodedPath,
        array $query,
        array $headers,
        string $payloadHash,
        DateTimeImmutable $now,
    ): array {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $date = $now->format('Ymd');

        $signed = [];
        foreach ($headers as $name => $value) {
            $signed[strtolower($name)] = self::normalizeHeaderValue($value);
        }
        $signed['x-amz-date'] = $amzDate;
        $signed['x-amz-content-sha256'] = $payloadHash;
        $token = $this->credentials->sessionToken();
        if ($token !== null) {
            $signed['x-amz-security-token'] = $token;
        }
        ksort($signed, SORT_STRING);

        $canonicalHeaders = '';
        foreach ($signed as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $signedHeaders = implode(';', array_keys($signed));

        $canonical = implode("\n", [
            strtoupper($method),
            $encodedPath === '' ? '/' : $encodedPath,
            self::canonicalQuery($query),
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);
        $scope = $date . '/' . $this->region . '/' . $this->service . '/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date));

        $signed['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->credentials->accessKeyId . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;

        return $signed;
    }

    /**
     * Query-string signing (pre-signed URL). Only the `host` header is signed, the payload is `UNSIGNED-PAYLOAD`.
     *
     * @param array<string, string> $query extra unencoded query parameters
     * @return string the complete, encoded query string including `X-Amz-Signature`
     */
    public function presignQuery(
        string $method,
        string $host,
        string $encodedPath,
        array $query,
        int $expiresSeconds,
        DateTimeImmutable $now,
    ): string {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $date = $now->format('Ymd');
        $scope = $date . '/' . $this->region . '/' . $this->service . '/aws4_request';

        $query['X-Amz-Algorithm'] = 'AWS4-HMAC-SHA256';
        $query['X-Amz-Credential'] = $this->credentials->accessKeyId . '/' . $scope;
        $query['X-Amz-Date'] = $amzDate;
        $query['X-Amz-Expires'] = (string) $expiresSeconds;
        $query['X-Amz-SignedHeaders'] = 'host';
        $token = $this->credentials->sessionToken();
        if ($token !== null) {
            $query['X-Amz-Security-Token'] = $token;
        }

        $canonicalQuery = self::canonicalQuery($query);
        $canonical = implode("\n", [
            strtoupper($method),
            $encodedPath === '' ? '/' : $encodedPath,
            $canonicalQuery,
            'host:' . $host . "\n",
            'host',
            'UNSIGNED-PAYLOAD',
        ]);
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date));

        return $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }

    /** @param array<string, string> $query */
    public static function canonicalQuery(array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = [rawurlencode((string) $name), rawurlencode($value)];
        }
        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $pairs));
    }

    private static function normalizeHeaderValue(string $value): string
    {
        return trim((string) preg_replace('/[ \t]+/', ' ', $value));
    }

    private function signingKey(string $date): string
    {
        $key = hash_hmac('sha256', $date, 'AWS4' . $this->credentials->secretAccessKey(), true);
        $key = hash_hmac('sha256', $this->region, $key, true);
        $key = hash_hmac('sha256', $this->service, $key, true);

        return hash_hmac('sha256', 'aws4_request', $key, true);
    }
}
