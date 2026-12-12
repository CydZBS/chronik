<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$applied = Chronik\Db::migrate(Chronik\Db::connect(), dirname(__DIR__) . '/migrations');
echo $applied === [] ? "Nothing to migrate\n" : 'Applied: ' . implode(', ', $applied) . "\n";
