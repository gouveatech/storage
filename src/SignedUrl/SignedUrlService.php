<?php
declare(strict_types=1);

namespace GouveaTech\Storage\SignedUrl;

use DateTimeInterface;
use GouveaTech\Storage\Clock;
use GouveaTech\Storage\Exception\ExpiredSignatureException;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\InvalidSignatureException;
use GouveaTech\Storage\SignedOperation;
use GouveaTech\Storage\SignedUrl as SignedUrlValue;
use GouveaTech\Storage\StoragePath;
use GouveaTech\Storage\SystemClock;

/**
 * Creates and verifies HMAC-SHA256 signed URLs for files that the application itself serves.
 *
 * The signature covers a version tag, the operation, the expiry, the key id, the URL path and the *subject* (the
 * canonical identity of the file, e.g. `tenants/<id>/a.pdf`). Verification recomputes the subject from trusted
 * server-side state, so a URL minted for tenant A fails for tenant B and a read URL fails as a write. A signed URL
 * is a bearer credential: it can be replayed by anyone who has it until it expires. Keep lifetimes short, never log
 * the full URL, and serve it over HTTPS.
 */
final class SignedUrlService
{
    public const DEFAULT_MAX_LIFETIME = 604800;

    public function __construct(
        private readonly SigningKeys $keys,
        private readonly Clock $clock = new SystemClock(),
        private readonly int $maxLifetimeSeconds = self::DEFAULT_MAX_LIFETIME,
    ) {
        if ($maxLifetimeSeconds < 1 || $maxLifetimeSeconds > 31_536_000) {
            throw new InvalidConfigurationException('The maximum signed URL lifetime is out of range.');
        }
    }

    public function create(
        string $baseUrl,
        StoragePath $urlPath,
        string $subject,
        SignedOperation $operation,
        DateTimeInterface $expiresAt,
    ): SignedUrlValue {
        if ($urlPath->isRoot() || $subject === '' || str_contains($subject, "\0")) {
            throw new InvalidConfigurationException('A signed URL needs a file path and a subject.');
        }
        if (preg_match('#\A(?:https?://[A-Za-z0-9.\-\[\]:]+)?(?:/[A-Za-z0-9._~\-/]*)?\z#D', $baseUrl) !== 1 || str_ends_with($baseUrl, '/')) {
            throw new InvalidConfigurationException('The signed URL base must be an origin and optional path without a trailing slash, query or fragment.');
        }
        $now = $this->clock->now()->getTimestamp();
        $expires = $expiresAt->getTimestamp();
        if ($expires <= $now || $expires - $now > $this->maxLifetimeSeconds) {
            throw new InvalidConfigurationException('The expiry must be in the future and within the maximum lifetime.');
        }

        $kid = $this->keys->activeId();
        $signature = $this->sign($operation->value, $expires, $kid, $urlPath->value(), $subject, (string) $this->keys->secret($kid));
        $encodedPath = implode('/', array_map('rawurlencode', $urlPath->segments()));
        $url = $baseUrl . '/' . $encodedPath . '?op=' . $operation->value . '&exp=' . $expires . '&kid=' . $kid . '&sig=' . $signature;

        return new SignedUrlValue($url, $expiresAt instanceof \DateTimeImmutable ? $expiresAt : \DateTimeImmutable::createFromInterface($expiresAt));
    }

    /**
     * @param array<array-key, mixed> $query the parsed query string of the request (`$_GET`)
     *
     * @throws InvalidSignatureException when anything is malformed, mismatched or forged
     * @throws ExpiredSignatureException when the signature is genuine but past its expiry
     */
    public function verify(StoragePath $urlPath, string $subject, array $query, SignedOperation $expected): void
    {
        if (count($query) !== 4) {
            throw new InvalidSignatureException('The signed URL has unexpected parameters.');
        }
        $op = $query['op'] ?? null;
        $exp = $query['exp'] ?? null;
        $kid = $query['kid'] ?? null;
        $sig = $query['sig'] ?? null;
        if (!is_string($op) || !is_string($exp) || !is_string($kid) || !is_string($sig)
            || preg_match('/\A[1-9][0-9]{0,10}\z/D', $exp) !== 1
            || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $sig) !== 1
        ) {
            throw new InvalidSignatureException('The signed URL is malformed.');
        }
        $secret = $this->keys->secret($kid);
        if ($secret === null || $op !== $expected->value) {
            throw new InvalidSignatureException('The signed URL is not valid for this operation.');
        }
        $expires = (int) $exp;
        $known = $this->sign($op, $expires, $kid, $urlPath->value(), $subject, $secret);
        if (!hash_equals($known, $sig)) {
            throw new InvalidSignatureException('The signed URL signature does not match.');
        }
        if ($this->clock->now()->getTimestamp() >= $expires) {
            throw new ExpiredSignatureException('The signed URL has expired.');
        }
    }

    private function sign(string $operation, int $expires, string $kid, string $urlPath, string $subject, string $secret): string
    {
        $message = "GTSU1\n" . $operation . "\n" . $expires . "\n" . $kid . "\n"
            . strlen($urlPath) . ':' . $urlPath . "\n" . strlen($subject) . ':' . $subject;

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $message, $secret, true)), '+/', '-_'), '=');
    }
}
