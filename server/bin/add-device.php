<?php

declare(strict_types=1);

// Usage: php add-device.php <name> > token-file. The token is only shown here, once.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$name = $argv[1] ?? '';
if (!preg_match('/^[\w-]{1,64}$/', $name)) {
    fwrite(STDERR, "usage: add-device.php <name>\n");
    exit(1);
}
$token = bin2hex(random_bytes(32));
Chronik\Db::connect()
    ->prepare('INSERT INTO devices (name, token_hash, created_ms) VALUES (?, ?, ?)')
    ->execute([$name, hash('sha256', $token), (int) (microtime(true) * 1000)]);
echo $token, "\n";
