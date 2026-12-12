<?php

declare(strict_types=1);

namespace Chronik;

use PDO;

/** Single-account login: the account lives in the settings table. */
final class Auth
{
    private const WINDOW_MS = 900_000;
    private const MAX_PER_IP = 5;
    // Failures from all addresses together; the address of the last successful login is spared.
    private const MAX_GLOBAL = 50;
    private const SESSION_SECONDS = 2_592_000;
    // A real cost-12 hash of a random string, verified when no account is set, so timing stays the same.
    private const DUMMY_HASH = '$2y$12$puQ8vPToyZoUcnA5ZcHpderBWhber6nJMJIh5tjSZH.BQ0Rb8RcT.';

    public function __construct(private PDO $db)
    {
    }

    public static function startSession(): void
    {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', (string) self::SESSION_SECONDS);
        session_name('chronik');
        session_set_cookie_params([
            'lifetime' => self::SESSION_SECONDS,
            'path' => '/',
            'secure' => Env::get('APP_ENV') !== 'local',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();
    }

    /**
     * SECURITY: local-only auto-login, disabled in production.
     * Both variables are needed, and the request must reach the app directly: from loopback or the
     * Docker host gateway, on a localhost name, with no proxy header and no bundled Caddy.
     * isLoggedIn() also refuses it once an account exists, so a real server never opens.
     */
    public static function autoLogin(): bool
    {
        if (Env::get('APP_ENV') !== 'local' || Env::get('CHRONIK_AUTO_LOGIN') !== '1' || Env::get('CHRONIK_DOMAIN') !== '') {
            return false;
        }
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_REAL_IP'] as $header) {
            if (isset($_SERVER[$header])) {
                return false;
            }
        }
        $client = self::plainIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $loopback = $client === '::1' || str_starts_with($client, '127.');
        // The gateway is the Docker host only inside a container; elsewhere it is the router.
        $viaHost = is_file('/.dockerenv') && $client !== '' && $client === self::defaultGateway();
        if (!$loopback && !$viaHost) {
            return false;
        }
        $host = strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** The default gateway of this machine, which is the host when running in Docker. */
    public static function defaultGateway(string $routes = '/proc/net/route'): ?string
    {
        foreach (@file($routes, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (($fields[1] ?? '') === '00000000' && preg_match('/^[0-9A-F]{8}$/i', $fields[2] ?? '')) {
                return implode('.', array_reverse(array_map('hexdec', str_split($fields[2], 2))));
            }
        }
        return null;
    }

    /** An IPv4-mapped IPv6 address back to plain IPv4. */
    private static function plainIp(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }
        return $ip;
    }

    public function isLoggedIn(): bool
    {
        if (self::autoLogin() && Db::setting($this->db, 'admin_password_hash') === null) {
            return true;
        }
        $mark = $_SESSION['chronik_mark'] ?? null;
        $authAt = $_SESSION['chronik_auth_at'] ?? 0;
        return is_string($mark) && hash_equals($this->mark(), $mark)
            && time() - $authAt < self::SESSION_SECONDS;
    }

    /** Changing the password closes every open session. */
    private function mark(): string
    {
        return hash('sha256', (string) Db::setting($this->db, 'admin_password_hash'));
    }

    /**
     * The address a login failure counts against: IPv6 by /64, since one host often holds a whole /64.
     */
    public static function clientKey(string $ip): string
    {
        $ip = self::plainIp($ip);
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }
        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * Returns 'ok', 'failed' or 'throttled'. The attempt is recorded before the password is checked,
     * so parallel requests cannot test more passwords than the limit allows.
     */
    public function attempt(string $user, string $password, string $ip, int $nowMs): string
    {
        $key = self::clientKey($ip);
        $since = $nowMs - self::WINDOW_MS;
        $this->db->prepare('DELETE FROM login_failures WHERE failed_ms < ?')->execute([$since]);
        $this->db->prepare('INSERT INTO login_failures (ip, failed_ms) VALUES (?, ?)')->execute([$key, $nowMs]);
        $attemptId = (int) $this->db->lastInsertId();

        $stmt = $this->db->prepare('SELECT COUNT(*), SUM(ip = ?) FROM login_failures WHERE failed_ms >= ?');
        $stmt->execute([$key, $since]);
        [$all, $mine] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
        $trusted = Db::setting($this->db, 'last_login_key') === $key;
        if ($mine > self::MAX_PER_IP || ($all > self::MAX_GLOBAL && !$trusted)) {
            // A refused request is not a failure: it does not extend the lockout.
            $this->db->prepare('DELETE FROM login_failures WHERE id = ?')->execute([$attemptId]);
            return 'throttled';
        }

        $expectedUser = Db::setting($this->db, 'admin_user');
        $hash = Db::setting($this->db, 'admin_password_hash');
        // The password is always checked against the real hash, so a wrong login costs the same time.
        $passwordOk = password_verify($password, $hash ?? self::DUMMY_HASH);
        $userOk = $expectedUser !== null && hash_equals($expectedUser, $user);
        if (!$userOk || !$passwordOk || $hash === null) {
            return 'failed';
        }

        $this->db->prepare('DELETE FROM login_failures WHERE id = ?')->execute([$attemptId]);
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            // Only if no parallel login upgraded it first: a second rewrite would close that session.
            $this->db->prepare("UPDATE settings SET value = ? WHERE name = 'admin_password_hash' AND value = ?")
                ->execute([password_hash($password, PASSWORD_DEFAULT), $hash]);
        }
        Db::setSetting($this->db, 'last_login_key', $key);
        session_regenerate_id(true);
        $_SESSION['chronik_mark'] = $this->mark();
        $_SESSION['chronik_auth_at'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        return 'ok';
    }

    public function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    public static function csrfToken(): string
    {
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
        return $_SESSION['csrf'];
    }

    public static function checkCsrf(mixed $token): bool
    {
        return is_string($token) && isset($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
    }
}
