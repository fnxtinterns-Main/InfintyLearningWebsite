<?php
declare(strict_types=1);

namespace App;

/**
 * Centralized PHP exception & fatal error monitor with deduplicated email alerts (#30).
 */
final class ErrorMonitor
{
    private static bool $registered = false;

    public static function register(?callable $onFatalRender = null): void
    {
        if (self::$registered) return;
        self::$registered = true;

        set_exception_handler(function (\Throwable $e) use ($onFatalRender): void {
            self::report($e);
            if ($onFatalRender) {
                $onFatalRender();
            }
        });

        register_shutdown_function(function () use ($onFatalRender): void {
            $err = error_get_last();
            if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $ex = new \ErrorException($err['message'], 0, $err['type'], $err['file'], $err['line']);
                self::report($ex);
                if ($onFatalRender) {
                    $onFatalRender();
                }
            }
        });
    }

    public static function report(\Throwable $e): void
    {
        $msg = self::scrub($e->getMessage());
        $uri = self::scrub((string)($_SERVER['REQUEST_URI'] ?? 'cli'));
        $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'CLI');
        $logLine = sprintf(
            "[%s] %s %s | %s in %s:%d\n",
            gmdate('c'),
            $method,
            $uri,
            $msg,
            basename($e->getFile()),
            $e->getLine()
        );

        error_log(trim($logLine));
        $logDir = (defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__)) . '/logs';
        if (is_dir($logDir) && is_writable($logDir)) {
            @file_put_contents($logDir . '/error_monitor.log', $logLine, FILE_APPEND | LOCK_EX);
        }

        self::maybeSendAlert($e, $msg, $uri, $method);
        try {
            DiscordNotifier::sendException($e, $method, $uri);
        } catch (\Throwable $ignored) {}
    }

    private static function maybeSendAlert(\Throwable $e, string $msg, string $uri, string $method): void
    {
        $alertEmail = (string)Env::get('ALERT_EMAIL', '');
        if ($alertEmail === '' || !filter_var($alertEmail, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        // Deduplicate: at most 1 alert per error location per 15 minutes
        $sig = hash('sha256', $e->getFile() . ':' . $e->getLine() . ':' . get_class($e));
        $lockFile = sys_get_temp_dir() . '/il_err_alert_' . $sig . '.lock';
        if (is_file($lockFile) && (time() - (int)filemtime($lockFile)) < 900) {
            return;
        }
        @touch($lockFile);

        try {
            $subject = '[Infinity Learning Alert] ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine();
            $body = '<p><strong>Error:</strong> ' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p>'
                  . '<p><strong>Location:</strong> ' . htmlspecialchars(basename($e->getFile()) . ':' . $e->getLine(), ENT_QUOTES, 'UTF-8') . '</p>'
                  . '<p><strong>Request:</strong> ' . htmlspecialchars($method . ' ' . $uri, ENT_QUOTES, 'UTF-8') . '</p>'
                  . '<p><strong>Time (UTC):</strong> ' . gmdate('c') . '</p>';
            Mailer::send($alertEmail, $subject, $body);
        } catch (\Throwable $mailErr) {
            error_log('ErrorMonitor alert send failed: ' . $mailErr->getMessage());
        }
    }

    private static function scrub(string $text): string
    {
        return (string)preg_replace('/(password|passwd|pwd|secret|token|api_key|razorpay_key_secret)\s*[=:]\s*\S+/i', '$1=[REDACTED]', $text);
    }
}
