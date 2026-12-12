<?php

declare(strict_types=1);

// Fills a throwaway local database with plausible weeks, to look at the dashboard while real
// data is thin. Usage: APP_ENV=local php server/bin/seed-demo.php. Never meant for a real server.

require dirname(__DIR__) . '/src/bootstrap.php';

use Chronik\Db;
use Chronik\Env;

if (PHP_SAPI !== 'cli' || Env::get('APP_ENV') !== 'local') {
    fwrite(STDERR, "local only\n");
    exit(1);
}

$db = Db::connect();
// APP_ENV can be forced on any machine: the data itself tells a real database apart.
$real = (int) $db->query("SELECT COUNT(*) FROM devices WHERE agent_version IS NULL OR agent_version <> 'demo'")->fetchColumn();
if ($real > 0) {
    fwrite(STDERR, "real devices found\n");
    exit(1);
}
$db->beginTransaction();
$db->exec('DELETE FROM spans');
$db->exec('DELETE FROM heartbeats');
$db->exec('DELETE FROM devices');
$insertDevice = $db->prepare('INSERT INTO devices (name, token_hash, created_ms, last_seen_ms, agent_version, clock_skew_ms) VALUES (?, ?, ?, ?, ?, ?)');
$now = (int) (microtime(true) * 1000);
$insertDevice->execute(['fixe', hash('sha256', 'demo-fixe'), $now, $now - 30000, 'demo', 120]);
$fixe = (int) $db->lastInsertId();
$insertDevice->execute(['portable', hash('sha256', 'demo-portable'), $now, $now - 26 * 3600000, 'demo', -1700]);
$portable = (int) $db->lastInsertId();

mt_srand(44);
$apps = [['windowsterminal.exe', null], ['claude.exe', null], ['claude.exe', null], ['code.exe', null], ['chrome.exe', 'Profile 1'], ['chrome.exe', 'Profile 1'], ['chrome.exe', 'Default'], ['chrome.exe', 'Profile 2'], ['excel.exe', null], ['discord.exe', null]];
$insert = $db->prepare('INSERT INTO spans (device_id, span_id, start_ms, end_ms, input_polls, app, profile, end_reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');

$work = static function (int $device, string $date, int $from, int $to) use ($apps, $insert): void {
    $cursor = strtotime($date . ' 00:00:00 Europe/Paris') * 1000 + $from * 60000;
    $end = min(strtotime($date . ' 00:00:00 Europe/Paris') * 1000 + $to * 60000, (int) (microtime(true) * 1000));
    while ($cursor < $end) {
        $length = mt_rand(2, 14) * 60000;
        [$app, $profile] = $apps[mt_rand(0, count($apps) - 1)];
        $stop = min($end, $cursor + $length);
        $id = sprintf('%08x-0000-4000-8000-%012x', mt_rand(0, 0xffffff), $cursor & 0xffffffffffff);
        $insert->execute([$device, $id, $cursor, $stop, mt_rand(3, 30), $app, $profile, 'app']);
        $cursor = $stop + mt_rand(0, 3) * 60000;
    }
};

for ($back = (int) (getenv('SEED_DAYS') ?: 80); $back >= 0; $back--) {
    $date = date('Y-m-d', strtotime("-{$back} days"));
    $weekday = (int) date('N', strtotime($date));
    if ($weekday >= 6) {
        if (mt_rand(0, 9) < 3) {
            $work($fixe, $date, 600 + mt_rand(0, 60), 690 + mt_rand(0, 120));
        }
        continue;
    }
    if (mt_rand(0, 19) === 0) {
        continue;
    }
    $device = mt_rand(0, 4) === 0 ? $portable : $fixe;
    $start = 500 + mt_rand(-35, 45);
    $work($device, $date, $start, 750 + mt_rand(-15, 20));
    $work($device, $date, 825 + mt_rand(-10, 30), 1080 + mt_rand(-40, 70) + ($weekday === 5 ? -120 : 0));
    if (mt_rand(0, 9) < 3) {
        $work($device, $date, 1260 + mt_rand(-20, 30), 1350 + mt_rand(0, 150));
    }
}
$db->commit();
echo $db->query('SELECT COUNT(*) FROM spans')->fetchColumn(), " spans\n";
