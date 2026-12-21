<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\NamespacedStorage;

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-storage-tenants-' . bin2hex(random_bytes(4));
$disk = new LocalStorage($root, createRoot: true);

// Build one view per tenant, per work unit, from an identifier you already validated (e.g. from gouveatech/multitenant).
$acme = NamespacedStorage::forTenant($disk, 'acme');
$globex = NamespacedStorage::forTenant($disk, 'globex');

$acme->write('contracts/2026.txt', 'acme secret');
echo 'acme sees: ', implode(',', array_map(static fn ($f): string => $f->path->value(), $acme->list()->files)), PHP_EOL;
echo 'globex sees: ', var_export($globex->list()->files, true), PHP_EOL;
echo 'globex can read acme file: ', var_export($globex->exists('contracts/2026.txt'), true), PHP_EOL;

// The tenant identifier becomes one opaque, encoded path segment; it can never add separators or '..'.
echo 'namespace for "../../x": ', NamespacedStorage::tenantNamespace('../../x')->value(), PHP_EOL;

$acme->delete('contracts/2026.txt');
echo "tenant example ok\n";
