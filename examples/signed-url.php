<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GouveaTech\Storage\Exception\ExpiredSignatureException;
use GouveaTech\Storage\Exception\InvalidSignatureException;
use GouveaTech\Storage\FixedClock;
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\NamespacedStorage;
use GouveaTech\Storage\SignedUrl\SignedUrlService;
use GouveaTech\Storage\SignedUrl\SigningKeys;

$clock = new FixedClock(new DateTimeImmutable('2026-12-20T12:00:00Z'));   // injectable clock; use SystemClock in production
$keys = new SigningKeys('k1', ['k1' => random_bytes(32)]);                // load real keys from a secret store, not source code
$signer = new SignedUrlService($keys, $clock);

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-storage-signed-' . bin2hex(random_bytes(4));
$disk = new LocalStorage($root, createRoot: true);
$acme = NamespacedStorage::forTenant($disk, 'acme', $signer, 'https://files.example.test/download');
$globex = NamespacedStorage::forTenant($disk, 'globex', $signer, 'https://files.example.test/download');
$acme->write('invoice.pdf', 'pdf bytes');

// A signed URL is a bearer credential: log only ->redacted(), serve it over HTTPS, keep lifetimes short.
$signed = $acme->temporaryUrl('invoice.pdf', $clock->now()->modify('+10 minutes'));
echo 'log-safe form: ', $signed, PHP_EOL;

parse_str((string) parse_url($signed->url(), PHP_URL_QUERY), $query);   // in a controller: $request->getQueryParams()
echo 'acme verifies: ', $acme->verifySignedUrl('invoice.pdf', $query)->value(), PHP_EOL;

try {
    $globex->verifySignedUrl('invoice.pdf', $query);
    echo "UNEXPECTED: other tenant accepted\n";
    exit(1);
} catch (InvalidSignatureException) {
    echo "other tenant: refused\n";
}

$clock->set($clock->now()->modify('+11 minutes'));
try {
    $acme->verifySignedUrl('invoice.pdf', $query);
    echo "UNEXPECTED: expired URL accepted\n";
    exit(1);
} catch (ExpiredSignatureException) {
    echo "after expiry: refused\n";
}
echo "signed url example ok\n";
