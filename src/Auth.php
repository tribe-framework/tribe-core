<?php
namespace Tribe;

class Auth {
    public const COOKIE = 'tribe_session';
    public const SESSION_KEY_MARKER = 'junction_session';

    private const IDLE_SECONDS = 43200;
    private const ABSOLUTE_SECONDS = 604800;
    private const TOUCH_SECONDS = 300;
    private const MAX_FAILURES = 10;
    private const FAILURE_WINDOW = 900;

    public static function env(string $key, string $default = ''): string
    {
        $value = $_ENV[$key] ?? getenv($key);
        return ($value === false || $value === null) ? $default : (string) $value;
    }

    public static function origin(?string $url): ?string
    {
        if (!$url) {
            return null;
        }

        $parts = parse_url(trim($url));
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;

        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }

        return $scheme . '://' . $host . ($port ? ':' . $port : '');
    }

    public static function trustedOrigins(): array
    {
        $origins = [];

        $junction = self::origin(self::env('JUNCTION_URL'));
        if ($junction) {
            $origins[] = $junction;
        }

        $port = self::env('JUNCTION_PORT');
        if ($port !== '' && ctype_digit($port)) {
            $origins[] = 'http://localhost:' . $port;
            $origins[] = 'http://127.0.0.1:' . $port;
        }

        return array_values(array_unique($origins));
    }

    public static function isTrustedOrigin(?string $origin): bool
    {
        $normalized = self::origin($origin);
        return $normalized !== null && in_array($normalized, self::trustedOrigins(), true);
    }

    public static function requestOriginIsTrusted(): bool
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

        if ($origin !== '') {
            return self::isTrustedOrigin($origin);
        }

        return ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin';
    }

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        return strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    private static function sessionOptions(bool $readAndClose = false): array
    {
        $options = [
            'name' => self::COOKIE,
            'use_strict_mode' => 1,
            'use_only_cookies' => 1,
            'use_trans_sid' => 0,
            'gc_maxlifetime' => self::IDLE_SECONDS,
            'cookie_lifetime' => 0,
            'cookie_path' => '/',
            'cookie_secure' => self::isHttps() ? 1 : 0,
            'cookie_httponly' => 1,
            'cookie_samesite' => 'Lax',
        ];

        if ($readAndClose) {
            $options['read_and_close'] = true;
        }

        return $options;
    }

    private static function fingerprint(): string
    {
        return hash_hmac('sha256', 'tribe-session', self::env('JUNCTION_PASSWORD'));
    }

    public static function sessionApiKey(): ?string
    {
        if (empty($_COOKIE[self::COOKIE]) || !self::requestOriginIsTrusted()) {
            return null;
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start(self::sessionOptions(true));
        }

        $data = $_SESSION;
        $now = time();

        $valid = !empty($data['apikey'])
            && hash_equals((string) ($data['fingerprint'] ?? ''), self::fingerprint())
            && ($now - (int) ($data['created'] ?? 0)) < self::ABSOLUTE_SECONDS
            && ($now - (int) ($data['last_seen'] ?? 0)) < self::IDLE_SECONDS;

        if (!$valid) {
            return null;
        }

        if (($now - (int) $data['last_seen']) > self::TOUCH_SECONDS && session_status() !== PHP_SESSION_ACTIVE) {
            session_start(self::sessionOptions());
            $_SESSION['last_seen'] = $now;
            session_write_close();
        }

        return (string) $data['apikey'];
    }

    public static function isLoggedIn(): bool
    {
        $key = self::sessionApiKey();
        return $key !== null && self::findSessionKeyRecord($key) !== null;
    }

    public static function login(string $password): array
    {
        $expected = self::env('JUNCTION_PASSWORD');

        if ($expected === '') {
            return [500, ['authenticated' => false, 'error' => 'JUNCTION_PASSWORD is not configured.']];
        }

        if (self::isThrottled()) {
            return [429, ['authenticated' => false, 'error' => 'Too many failed attempts. Try again later.']];
        }

        if ($password === '' || !hash_equals($expected, $password)) {
            self::recordFailure();
            return [401, ['authenticated' => false]];
        }

        $apikey = self::resolveSessionKey();
        if ($apikey === null) {
            return [500, ['authenticated' => false, 'error' => 'Could not prepare a session API key.']];
        }

        self::clearFailures();

        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start(self::sessionOptions());
        }

        session_regenerate_id(true);
        $now = time();
        $_SESSION = [
            'apikey' => $apikey,
            'fingerprint' => self::fingerprint(),
            'created' => $now,
            'last_seen' => $now,
        ];
        session_write_close();

        return [200, ['authenticated' => true]];
    }

    public static function logout(): void
    {
        if (!empty($_COOKIE[self::COOKIE])) {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start(self::sessionOptions());
            }
            $_SESSION = [];
            session_destroy();
        }

        setcookie(self::COOKIE, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function loadKeyRecords(): array
    {
        $core = new \Tribe\Core;
        $ids = $core->getIDs(['type' => 'apikey_record'], '', 'id', 'DESC', false);

        if (!$ids) {
            return [];
        }

        return array_values(array_filter($core->getObjects($ids) ?: []));
    }

    private static function isUsableFullKey(array $record): bool
    {
        return !empty($record['apikey'])
            && empty($record['readonly'])
            && in_array($record['content_privacy'] ?? '', ['public', 'private'], true);
    }

    private static function findSessionKeyRecord(string $apikey): ?array
    {
        foreach (self::loadKeyRecords() as $record) {
            if (($record['apikey'] ?? null) === $apikey && self::isUsableFullKey($record)) {
                return $record;
            }
        }

        return null;
    }

    private static function resolveSessionKey(): ?string
    {
        foreach (self::loadKeyRecords() as $record) {
            if (($record['managed_by'] ?? '') === self::SESSION_KEY_MARKER && self::isUsableFullKey($record)) {
                return $record['apikey'];
            }
        }

        $apikey = bin2hex(random_bytes(32));
        $core = new \Tribe\Core;
        $id = $core->pushObject([
            'type' => 'apikey_record',
            'title' => 'Junction session',
            'apikey' => $apikey,
            'readonly' => false,
            'devmode' => false,
            'whitelisted_domains' => '',
            'managed_by' => self::SESSION_KEY_MARKER,
            'content_privacy' => 'private',
        ]);

        return $id ? $apikey : null;
    }

    private static function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $real = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));

        $remote_is_internal = filter_var($remote, FILTER_VALIDATE_IP) !== false
            && filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;

        if ($remote_is_internal && filter_var($real, FILTER_VALIDATE_IP) !== false) {
            return $real;
        }

        return $remote !== '' ? $remote : 'unknown';
    }

    private static function throttleFile(): string
    {
        $ip = self::clientIp();
        return rtrim(sys_get_temp_dir(), '/') . '/tribe_auth_' . hash('sha256', $ip) . '.json';
    }

    private static function readFailures(): array
    {
        $file = self::throttleFile();
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        if (!is_array($data) || (time() - (int) ($data['first'] ?? 0)) > self::FAILURE_WINDOW) {
            return ['count' => 0, 'first' => time()];
        }

        return $data;
    }

    private static function isThrottled(): bool
    {
        return self::readFailures()['count'] >= self::MAX_FAILURES;
    }

    private static function recordFailure(): void
    {
        $data = self::readFailures();
        $data['count']++;
        @file_put_contents(self::throttleFile(), json_encode($data), LOCK_EX);
    }

    private static function clearFailures(): void
    {
        @unlink(self::throttleFile());
    }
}