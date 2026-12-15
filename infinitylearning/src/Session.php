<?php
declare(strict_types=1);

namespace App;

use Throwable;

final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $config = require BASE_PATH . '/config/config.php';

        // Configure Redis for sessions if enabled and extension is present
        $origSaveHandler = ini_get('session.save_handler') ?: 'files';
        $origSavePath = ini_get('session.save_path') ?: '';
        $redisConf = $config['redis'] ?? [];
        if (!empty($redisConf['enabled']) && !empty($redisConf['sessions']) && extension_loaded('redis')) {
            self::configureRedisSession($redisConf);
        }

        @ini_set('session.gc_maxlifetime', '2592000');
        @ini_set('session.cookie_lifetime', '2592000');

        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                    || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
                    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

        $host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
        $cookieDomain = ($host === 'infintylearning.net' || str_ends_with($host, '.infintylearning.net'))
            ? '.infintylearning.net'
            : '';

        session_name($config['session']['name'] ?? 'il_session');
        session_set_cookie_params([
            'lifetime' => (int)($config['session']['lifetime'] ?? 2592000),
            'path'     => '/',
            'domain'   => $cookieDomain,
            'httponly' => true,
            'secure'   => $isSecure,
            'samesite' => 'Lax',
        ]);

        try {
            if (!@session_start()) {
                throw new \RuntimeException('session_start returned false');
            }
        } catch (Throwable $e) {
            error_log('Session start with Redis failed, falling back to files: ' . $e->getMessage());
            ini_set('session.save_handler', $origSaveHandler === 'redis' ? 'files' : $origSaveHandler);
            ini_set('session.save_path', $origSavePath);
            @session_start();
        }
    }

    private static function configureRedisSession(array $redisConf): void
    {
        try {
            $host = $redisConf['host'] ?? '127.0.0.1';
            $port = (int)($redisConf['port'] ?? 6379);
            $pass = $redisConf['password'] ?? '';
            $timeout = (float)($redisConf['timeout'] ?? 1.5);

            // Fast connection probe before setting session save_handler
            if (!class_exists('Redis')) {
                return;
            }
            $redisClass = 'Redis';
            $test = new $redisClass();
            if (@$test->connect($host, $port, $timeout)) {
                if ($pass !== '') {
                    $test->auth($pass);
                }
                $test->ping();
                $test->close();

                ini_set('session.save_handler', 'redis');
                $endpoint = str_starts_with($host, 'tls://') || str_starts_with($host, 'tcp://')
                    ? "{$host}:{$port}"
                    : "tcp://{$host}:{$port}";
                $savePath = "{$endpoint}?timeout={$timeout}&prefix=il_sess_";
                if ($pass !== '') {
                    $savePath .= "&auth=" . urlencode($pass);
                }
                ini_set('session.save_path', $savePath);
            }
        } catch (Throwable $e) {
            error_log('Redis session setup error, falling back to files: ' . $e->getMessage());
            ini_set('session.save_handler', 'files');
        }
    }

    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function flash(string $key, ?string $message = null): ?string
    {
        if ($message !== null) {
            $_SESSION['_flash'][$key] = $message;
            return null;
        }
        $value = $_SESSION['_flash'][$key] ?? null;
        unset($_SESSION['_flash'][$key]);
        return $value;
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        return !empty($_SESSION['_csrf']) && is_string($token) && hash_equals($_SESSION['_csrf'], $token);
    }
}