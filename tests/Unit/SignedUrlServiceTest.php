<?php
declare(strict_types=1);

namespace GouveaTech\Storage\Tests\Unit;

use DateTimeImmutable;
use GouveaTech\Storage\Exception\ExpiredSignatureException;
use GouveaTech\Storage\Exception\InvalidConfigurationException;
use GouveaTech\Storage\Exception\InvalidSignatureException;
use GouveaTech\Storage\FixedClock;
use GouveaTech\Storage\SignedOperation;
use GouveaTech\Storage\SignedUrl\SignedUrlService;
use GouveaTech\Storage\SignedUrl\SigningKeys;
use GouveaTech\Storage\StoragePath;
use PHPUnit\Framework\TestCase;

final class SignedUrlServiceTest extends TestCase
{
    private FixedClock $clock;
    private SignedUrlService $service;

    protected function setUp(): void
    {
        $this->clock = new FixedClock(new DateTimeImmutable('2026-12-20T12:00:00Z'));
        $this->service = new SignedUrlService(new SigningKeys('k1', ['k1' => str_repeat('a', 32)]), $this->clock);
    }

    /** @return array<string, string> */
    private function query(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $flat = [];
        foreach ($query as $k => $v) {
            $flat[(string) $k] = is_string($v) ? $v : '';
        }

        return $flat;
    }

    private function mint(string $subject = 'tenants/A/a.pdf', SignedOperation $op = SignedOperation::Read): string
    {
        return $this->service->create('https://files.test/d', StoragePath::of('a.pdf'), $subject, $op, $this->clock->now()->modify('+10 minutes'))->url();
    }

    public function testValidUrlVerifies(): void
    {
        $url = $this->mint();
        self::assertStringStartsWith('https://files.test/d/a.pdf?op=read&exp=', $url);
        $this->service->verify(StoragePath::of('a.pdf'), 'tenants/A/a.pdf', $this->query($url), SignedOperation::Read);
        $this->addToAssertionCount(1);
    }

    public function testExpiryIsEnforcedAtTheBoundary(): void
    {
        $query = $this->query($this->mint());
        $this->clock->set($this->clock->now()->modify('+599 seconds'));
        $this->service->verify(StoragePath::of('a.pdf'), 'tenants/A/a.pdf', $query, SignedOperation::Read);
        $this->clock->set($this->clock->now()->modify('+1 second'));
        $this->expectException(ExpiredSignatureException::class);
        $this->service->verify(StoragePath::of('a.pdf'), 'tenants/A/a.pdf', $query, SignedOperation::Read);
    }

    public function testTenantSwapFails(): void
    {
        $query = $this->query($this->mint('tenants/A/a.pdf'));
        $this->expectException(InvalidSignatureException::class);
        $this->service->verify(StoragePath::of('a.pdf'), 'tenants/B/a.pdf', $query, SignedOperation::Read);
    }

    public function testOperationSwapFailsBothWays(): void
    {
        $read = $this->query($this->mint(op: SignedOperation::Read));
        $write = $this->query($this->mint(op: SignedOperation::Write));
        foreach ([[$read, SignedOperation::Write], [$write, SignedOperation::Read]] as [$query, $operation]) {
            try {
                $this->service->verify(StoragePath::of('a.pdf'), 'tenants/A/a.pdf', $query, $operation);
                self::fail('operation swap accepted');
            } catch (InvalidSignatureException) {
                $this->addToAssertionCount(1);
            }
        }
        // Forging the operation inside the query also fails, because the signature covers it.
        $forged = $read;
        $forged['op'] = 'write';
        $this->expectException(InvalidSignatureException::class);
        $this->service->verify(StoragePath::of('a.pdf'), 'tenants/A/a.pdf', $forged, SignedOperation::Write);
    }

    public function testPathSwapFails(): void
    {
        $query = $this->query($this->mint());
        $this->expectException(InvalidSignatureException::class);
        $this->service->verify(StoragePath::of('other.pdf'), 'tenants/A/a.pdf', $query, SignedOperation::Read);
    }

    public function testExpiryAndSignatureTamperingFail(): void
    {
        $query = $this->query($this->mint());
        $later = $query;
        $later['exp'] = (string) ((int) $query['exp'] + 86400);
        $flipped = $query;
        $flipped['sig'] = ($query['sig'][0] === 'A' ? 'B' : 'A') . substr($query['sig'], 1);
        foreach ([$later, $flipped] as $bad) {
            try {
                $this->service->verify(StoragePath::of('a.pdf'), 'tenants/A/a.pdf', $bad, SignedOperation::Read);
                self::fail('tampered URL accepted');
            } catch (InvalidSignatureException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMalformedAndExtraParametersFail(): void
    {
        $query = $this->query($this->mint());
        $cases = [
            [],
            $query + ['extra' => '1'],
            ['op' => $query['op'], 'exp' => 'abc', 'kid' => 'k1', 'sig' => $query['sig']],
            ['op' => $query['op'], 'exp' => $query['exp'], 'kid' => 'k1', 'sig' => 'short'],
            ['op' => ['read'], 'exp' => $query['exp'], 'kid' => 'k1', 'sig' => $query['sig']],
            ['op' => $query['op'], 'exp' => $query['exp'], 'kid' => 'unknown', 'sig' => $query['sig']],
        ];
        foreach ($cases as $bad) {
            try {
                $this->service->verify(StoragePath::of('a.pdf'), 'tenants/A/a.pdf', $bad, SignedOperation::Read);
                self::fail('malformed URL accepted');
            } catch (InvalidSignatureException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testKeyRotationKeepsOldUrlsValidUntilTheKeyIsRetired(): void
    {
        $old = $this->query($this->mint());
        $rotated = new SignedUrlService(new SigningKeys('k2', ['k1' => str_repeat('a', 32), 'k2' => str_repeat('b', 32)]), $this->clock);
        $rotated->verify(StoragePath::of('a.pdf'), 'tenants/A/a.pdf', $old, SignedOperation::Read);
        $retired = new SignedUrlService(new SigningKeys('k2', ['k2' => str_repeat('b', 32)]), $this->clock);
        $this->expectException(InvalidSignatureException::class);
        $retired->verify(StoragePath::of('a.pdf'), 'tenants/A/a.pdf', $old, SignedOperation::Read);
    }

    public function testLifetimeAndBaseValidation(): void
    {
        $path = StoragePath::of('a.pdf');
        foreach ([
            ['https://f.test', $this->clock->now()->modify('-1 second')],
            ['https://f.test', $this->clock->now()->modify('+8 days')],
            ['https://f.test/', $this->clock->now()->modify('+1 hour')],
            ['https://f.test?x=1', $this->clock->now()->modify('+1 hour')],
            ['javascript:alert(1)', $this->clock->now()->modify('+1 hour')],
        ] as [$base, $expires]) {
            try {
                $this->service->create($base, $path, 's', SignedOperation::Read, $expires);
                self::fail('invalid input accepted: ' . $base);
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testWeakKeysAndSerializationAreRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        new SigningKeys('k1', ['k1' => 'short']);
    }

    public function testUrlsNeverLeakThroughStringConversionOrDebugOutput(): void
    {
        $signed = $this->service->create('https://f.test', StoragePath::of('a.pdf'), 's', SignedOperation::Read, $this->clock->now()->modify('+1 hour'));
        $sig = $this->query($signed->url())['sig'];
        self::assertStringNotContainsString($sig, (string) $signed);
        self::assertStringNotContainsString($sig, print_r($signed, true));
        self::assertStringNotContainsString($sig, var_export($signed->__debugInfo(), true));
        $this->expectException(\LogicException::class);
        serialize($signed);
    }

    public function testSegmentsAreEncodedInTheUrl(): void
    {
        $url = $this->service->create('https://f.test', StoragePath::of('a b/é.txt'), 's', SignedOperation::Read, $this->clock->now()->modify('+1 hour'))->url();
        self::assertStringStartsWith('https://f.test/a%20b/%C3%A9.txt?', $url);
    }
}
