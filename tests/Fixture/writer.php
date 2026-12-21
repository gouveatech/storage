<?php
declare(strict_types=1);

// Child process used by the concurrency tests: writes many versions of one file, each version self-describing.
// usage: php writer.php <autoload> <root> <name> <rounds> <char> <noclobber 0|1>
$argv = [];
foreach (is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [] as $argument) {
    $argv[] = is_string($argument) ? $argument : '';
}

require $argv[1];

use GouveaTech\Storage\Exception\FileAlreadyExistsException;
use GouveaTech\Storage\Local\LocalStorage;
use GouveaTech\Storage\WriteOptions;

$storage = new LocalStorage($argv[2]);
$rounds = (int) $argv[4];
$noClobber = $argv[6] === '1';
$won = 0;
for ($i = 0; $i < $rounds; $i++) {
    $body = str_repeat($argv[5], 100000) . '|' . $argv[5];
    try {
        $storage->write($argv[3], $body, new WriteOptions(overwrite: !$noClobber));
        $won++;
    } catch (FileAlreadyExistsException) {
    } catch (\Throwable $failure) {
        // Windows can transiently deny a rename while another handle is open; only count real corruption.
        fwrite(STDERR, get_class($failure) . ': ' . $failure->getMessage() . "\n");
    }
}
echo $won;
