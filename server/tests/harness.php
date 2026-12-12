<?php

declare(strict_types=1);

$GLOBALS['failures'] = 0;
$GLOBALS['checks'] = 0;

function same(mixed $expected, mixed $actual, string $label): void
{
    $GLOBALS['checks']++;
    if ($expected !== $actual) {
        $GLOBALS['failures']++;
        fwrite(STDERR, "FAIL {$label}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
    }
}

function finish(): void
{
    echo "{$GLOBALS['checks']} checks, {$GLOBALS['failures']} failures\n";
    exit($GLOBALS['failures'] === 0 ? 0 : 1);
}
