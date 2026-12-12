<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Chronik\\')) {
        require __DIR__ . '/' . substr($class, strlen('Chronik\\')) . '.php';
    }
});

Chronik\Env::load(dirname(__DIR__, 2) . '/.env');
date_default_timezone_set('UTC');

ini_set('display_errors', '0');
set_exception_handler(static function (Throwable $error): void {
    error_log('chronik: ' . $error);
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(500);
    }
    echo PHP_SAPI === 'cli' ? "Error, see the log\n" : 'Erreur interne.';
    exit(1);
});
