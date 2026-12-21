<?php
declare(strict_types=1);

// Locates the Composer autoloader whether the example runs from the repository or from a consumer's vendor/ copy.
foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;

        return;
    }
}

fwrite(STDERR, "Run `composer install` first.\n");
exit(2);
