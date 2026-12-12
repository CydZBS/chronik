<?php

declare(strict_types=1);

// Usage: php rotate-device.php <name> > token-file. Revokes the old token at once.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$token = bin2hex(random_bytes(32));
$stmt = Chronik\Db::connect()->prepare('UPDATE devices SET token_hash = ? WHERE name = ?');
$stmt->execute([hash('sha256', $token), $argv[1] ?? '']);
if ($stmt->rowCount() !== 1) {
    fwrite(STDERR, "unknown device\n");
    exit(1);
}
echo $token, "\n";
