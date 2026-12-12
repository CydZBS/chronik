<?php

declare(strict_types=1);

// Usage: php set-login.php <user> < password-file. The password never goes through argv.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$user = $argv[1] ?? '';
$password = rtrim((string) stream_get_contents(STDIN), "\r\n");
if ($user === '' || strlen($password) < 12) {
    fwrite(STDERR, "usage: set-login.php <user> < password-file (12 characters minimum)\n");
    exit(1);
}
$db = Chronik\Db::connect();
Chronik\Db::setSetting($db, 'admin_user', $user);
Chronik\Db::setSetting($db, 'admin_password_hash', password_hash($password, PASSWORD_DEFAULT));
echo "Login updated\n";
