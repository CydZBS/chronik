<?php

declare(strict_types=1);

namespace Chronik;

use PDO;

final class Db
{
    public static function connect(): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            Env::get('DB_HOST', 'db'),
            Env::get('DB_PORT', '3306'),
            Env::get('DB_DATABASE', 'app'),
        );
        return new PDO($dsn, Env::get('DB_USERNAME', 'app'), Env::get('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    /** Applies pending migrations in file order and returns their names. */
    public static function migrate(PDO $db, string $dir): array
    {
        $db->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(190) PRIMARY KEY, applied_ms BIGINT NOT NULL)');
        $done = $db->query('SELECT name FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
        $applied = [];
        foreach (glob($dir . '/*.sql') as $file) {
            $name = basename($file);
            if (in_array($name, $done, true)) {
                continue;
            }
            foreach (array_filter(array_map('trim', explode(';', file_get_contents($file)))) as $statement) {
                $db->exec($statement);
            }
            $db->prepare('INSERT INTO migrations (name, applied_ms) VALUES (?, ?)')
                ->execute([$name, (int) (microtime(true) * 1000)]);
            $applied[] = $name;
        }
        return $applied;
    }

    /** The calendar of the dashboard: default zone, day cut and the zone changes entered by hand. */
    public static function calendar(PDO $db): Calendar
    {
        return new Calendar(
            Env::get('CHRONIK_TIMEZONE', 'Europe/Paris'),
            (int) self::setting($db, 'day_cut_hour', '4'),
            $db->query('SELECT from_date, zone FROM timezones')->fetchAll(PDO::FETCH_KEY_PAIR),
        );
    }

    public static function setting(PDO $db, string $name, ?string $default = null): ?string
    {
        $stmt = $db->prepare('SELECT value FROM settings WHERE name = ?');
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        return $value === false ? $default : (string) $value;
    }

    public static function setSetting(PDO $db, string $name, string $value): void
    {
        $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
            ->execute([$name, $value]);
    }
}
