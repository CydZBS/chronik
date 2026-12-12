<?php

declare(strict_types=1);

// Usage: php set-timezone.php                       lists the changes
//        php set-timezone.php <date> <zone>         from that logical day on, e.g. 2027-02-01 Asia/Tokyo
//        php set-timezone.php <date> --remove       drops the change of that day
// Before the first change, days use CHRONIK_TIMEZONE. Spans stay in UTC: only the display moves.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$db = Chronik\Db::connect();
[, $date, $zone] = $argv + [null, null, null];

if ($date !== null) {
    if (Chronik\Period::date($date) === null || $zone === null) {
        fwrite(STDERR, "usage: set-timezone.php <YYYY-MM-DD> <zone|--remove>\n");
        exit(1);
    }
    if ($zone === '--remove') {
        $stmt = $db->prepare('DELETE FROM timezones WHERE from_date = ?');
        $stmt->execute([$date]);
        if ($stmt->rowCount() !== 1) {
            fwrite(STDERR, "no change on {$date}\n");
            exit(1);
        }
    } elseif (!in_array($zone, DateTimeZone::listIdentifiers(), true)) {
        fwrite(STDERR, "unknown zone: {$zone}\n");
        exit(1);
    } else {
        $db->prepare('INSERT INTO timezones (from_date, zone) VALUES (?, ?) ON DUPLICATE KEY UPDATE zone = VALUES(zone)')->execute([$date, $zone]);
    }
}

echo 'Default: ', Chronik\Env::get('CHRONIK_TIMEZONE', 'Europe/Paris'), "\n";
foreach ($db->query('SELECT from_date, zone FROM timezones ORDER BY from_date') as $row) {
    echo "From {$row['from_date']}: {$row['zone']}\n";
}
