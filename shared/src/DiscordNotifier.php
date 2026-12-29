<?php
declare(strict_types=1);

namespace App;

/**
 * Centralized Discord webhook notifier with severity filtering, cooldown suppression,
 * recovery tracking, secret scrubbing, and recursion protection.
 */
final class DiscordNotifier
{
    private const LEVELS = [
        'info'      => 10,
        'warning'   => 20,
        'error'     => 30,
        'critical'  => 40,
        'recovered' => 50,
    ];

    private const COLORS = [
        'info'      => 3447003,   // Blue
        'warning'   => 16753920,  // Amber/Orange
        'error'     => 15158332,  // Red
        'critical'  => 10038562,  // Dark Crimson
        'recovered' => 3066993,   // Green
    ];

    private static bool $sending = false;

    public static function webhookForChannel(string $channel = 'alerts'): string
    {
        $envKey = match ($channel) {
            'deploy'  => 'ALERT_DEPLOY_WEBHOOK_URL',
            'reports' => 'ALERT_REPORT_WEBHOOK_URL',
            default   => 'ALERT_WEBHOOK_URL',
        };
        $url = trim((string)Env::get($envKey, ''));
        if ($url === '' && $envKey !== 'ALERT_WEBHOOK_URL') {
            $url = trim((string)Env::get('ALERT_WEBHOOK_URL', ''));
        }
        return $url;
    }

    public static function isEnabled(string $channel = 'alerts'): bool
    {
        $enabled = filter_var((string)Env::get('ALERT_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN);
        $url = self::webhookForChannel($channel);
        return $enabled && $url !== '' && self::isValidWebhookUrl($url);
    }

    public static function send(array $payload, string $channel = 'alerts'): bool
    {
        if (self::$sending || !self::isEnabled($channel) || !function_exists('curl_init')) {
            return false;
        }
        $url = self::webhookForChannel($channel);
        self::$sending = true;
        try {
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) return false;

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $json,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 5,
            ]);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_errno($ch);
            if (PHP_VERSION_ID < 80000) curl_close($ch);

            if ($err === 0 && $code >= 200 && $code < 300) {
                return true;
            }
            if ($code === 429 && is_string($resp)) {
                $data = json_decode($resp, true);
                $retryAfter = (float)($data['retry_after'] ?? 0);
                if ($retryAfter > 0 && $retryAfter <= 2.0) {
                    usleep((int)($retryAfter * 1_000_000));
                    $ch2 = curl_init($url);
                    curl_setopt_array($ch2, [
                        CURLOPT_POST           => true,
                        CURLOPT_POSTFIELDS     => $json,
                        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT => 3,
                        CURLOPT_TIMEOUT        => 5,
                    ]);
                    curl_exec($ch2);
                    $code2 = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                    if (PHP_VERSION_ID < 80000) curl_close($ch2);
                    return ($code2 >= 200 && $code2 < 300);
                }
            }
            return false;
        } catch (\Throwable $e) {
            return false;
        } finally {
            self::$sending = false;
        }
    }

    public static function sendAlert(
        string $component,
        string $severity,
        string $event,
        string $description = '',
        string $status = 'Action required',
        ?string $incidentKey = null,
        string $application = 'Infinity Learning',
        string $channel = 'alerts',
        bool $bypassMinLevel = false
    ): bool {
        $sev = strtolower(trim($severity));
        if (!isset(self::LEVELS[$sev])) $sev = 'error';

        $minSev = strtolower(trim((string)Env::get('ALERT_MIN_LEVEL', 'warning')));
        $minRank = self::LEVELS[$minSev] ?? self::LEVELS['warning'];
        if (!$bypassMinLevel && $sev !== 'recovered' && self::LEVELS[$sev] < $minRank) {
            return false;
        }

        $key = $incidentKey ?: ($component . '|' . $event);
        if ($sev !== 'recovered' && !self::shouldSendWithCooldown($key, $sev, $component, $event)) {
            return false;
        }

        $env  = strtoupper((string)Env::get('ALERT_ENVIRONMENT', (string)Env::get('APP_ENV', 'staging')));
        $host = gethostname() ?: 'server';
        $time = gmdate('d M Y H:i:s') . ' UTC';

        $cleanEvent = self::sanitize($event);
        $cleanDesc  = self::sanitize($description);
        $cleanComp  = self::sanitize($component);
        $cleanStat  = self::sanitize($status);

        $fields = [
            ['name' => 'Environment', 'value' => $env, 'inline' => true],
            ['name' => 'Application', 'value' => $application, 'inline' => true],
            ['name' => 'Severity',    'value' => strtoupper($sev), 'inline' => true],
            ['name' => 'Component',   'value' => $cleanComp, 'inline' => true],
            ['name' => 'Host',        'value' => $host, 'inline' => true],
            ['name' => 'Status',      'value' => $cleanStat, 'inline' => true],
        ];

        $embed = [
            'title'       => 'FUTURENXT SERVER MONITOR — ' . strtoupper($sev),
            'description' => "**{$cleanEvent}**" . ($cleanDesc !== '' ? "\n{$cleanDesc}" : ''),
            'color'       => self::COLORS[$sev] ?? self::COLORS['error'],
            'fields'      => $fields,
            'footer'      => ['text' => "{$env} · {$cleanComp} · {$time}"],
            'timestamp'   => gmdate('c'),
        ];

        return self::send([
            'username' => 'FutureNXT Server Monitor',
            'embeds'   => [$embed],
        ], $channel);
    }

    public static function markRecovered(string $incidentKey, string $component, string $event, string $description = 'Service is responding normally again.'): bool
    {
        $stateFile = self::stateFilePath($incidentKey);
        if (!is_file($stateFile)) {
            return false;
        }
        $data = json_decode((string)@file_get_contents($stateFile), true);
        @unlink($stateFile);
        if (!is_array($data) || empty($data['active'])) {
            return false;
        }
        return self::sendAlert($component, 'recovered', $event, $description, 'Healthy', $incidentKey);
    }

    public static function sendException(\Throwable $e, string $requestMethod = 'CLI', string $requestUri = ''): bool
    {
        $loc = basename($e->getFile()) . ':' . $e->getLine();
        $desc = sprintf("%s\nLocation: `%s`\nRequest: `%s %s`", self::sanitize($e->getMessage()), $loc, $requestMethod, self::sanitize($requestUri));
        $key = 'exc:' . $loc . ':' . get_class($e);
        return self::sendAlert('PHP Application', 'error', 'Uncaught ' . get_class($e), $desc, 'HTTP 500/503', $key);
    }

    public static function sendHealthAlert(string $component, string $severity, string $event, bool $healthy, string $description = ''): bool
    {
        $key = 'health:' . $component;
        if ($healthy) {
            return self::markRecovered($key, $component, $event, $description ?: 'Health check passed.');
        }
        return self::sendAlert($component, $severity, $event, $description, 'Service unavailable', $key);
    }

    public static function sendBackupAlert(bool $success, string $message, string $component = 'Backup'): bool
    {
        return self::sendAlert(
            $component,
            $success ? 'info' : 'critical',
            $success ? 'Backup operation completed' : 'Backup operation failed',
            $message,
            $success ? 'Completed' : 'Failed',
            'backup:' . $component,
            'Infinity Learning',
            'deploy',
            true
        );
    }

    public static function sendDeploymentAlert(bool $success, string $event, string $description = '', bool $rollback = false): bool
    {
        $sev = $rollback ? 'warning' : ($success ? 'info' : 'critical');
        return self::sendAlert('Deployment', $sev, $event, $description, $rollback ? 'Rolled back' : ($success ? 'Live' : 'Failed'), 'deploy:' . $event, 'Infinity Learning', 'deploy', true);
    }

    public static function sendDailyReport(array $rows, bool $healthy = true): bool
    {
        if (!self::isEnabled('reports')) {
            return false;
        }
        $env  = strtoupper((string)Env::get('ALERT_ENVIRONMENT', (string)Env::get('APP_ENV', 'staging')));
        $date = gmdate('d F Y');
        $fields = [];
        foreach ($rows as $label => $val) {
            $fields[] = ['name' => (string)$label, 'value' => (string)$val, 'inline' => true];
        }
        return self::send([
            'username' => 'FutureNXT Server Monitor',
            'embeds'   => [[
                'title'       => 'FUTURENXT — DAILY SERVER REPORT (' . ($healthy ? 'HEALTHY' : 'ATTENTION') . ')',
                'description' => "{$date} · {$env}",
                'color'       => $healthy ? self::COLORS['recovered'] : self::COLORS['warning'],
                'fields'      => $fields,
                'footer'      => ['text' => "{$env} · Daily Summary · " . gmdate('H:i:s') . ' UTC'],
                'timestamp'   => gmdate('c'),
            ]],
        ], 'reports');
    }

    public static function sendJobFailureAlert(int $jobId, string $jobType, int $attempts, string $error, bool $permanent = false): bool
    {
        $sev = $permanent ? 'error' : 'warning';
        $event = $permanent ? "Background job #{$jobId} permanently failed" : "Background job #{$jobId} failed (attempt {$attempts})";
        return self::sendAlert('JobQueue', $sev, $event, "Type: `{$jobType}`\nError: " . self::sanitize($error), $permanent ? 'Failed' : 'Retrying', "job:{$jobType}");
    }

    public static function isValidWebhookUrl(string $url): bool
    {
        return (bool)preg_match('#^https://(discord\.com|discordapp\.com)/api/webhooks/\d+/[A-Za-z0-9_-]+$#', $url);
    }

    public static function sanitize(string $text): string
    {
        $text = (string)preg_replace('#https://(discord\.com|discordapp\.com)/api/webhooks/\S+#i', '[REDACTED_WEBHOOK]', $text);
        $text = (string)preg_replace('/(password|passwd|pwd|secret|token|api_key|razorpay_key_secret)\s*[=:]\s*\S+/i', '$1=[REDACTED]', $text);
        $text = (string)preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $text);
        return mb_substr(trim($text), 0, 1500);
    }

    private static function stateDir(): string
    {
        $base = defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__);
        $dir = $base . '/storage/alerts';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir;
    }

    private static function stateFilePath(string $incidentKey): string
    {
        return self::stateDir() . '/inc_' . hash('sha256', $incidentKey) . '.json';
    }

    private static function shouldSendWithCooldown(string $incidentKey, string $sev, string $component, string $event): bool
    {
        $baseCooldown = max(30, (int)Env::get('ALERT_COOLDOWN_SECONDS', 300));
        $cooldown = match ($sev) {
            'critical' => max(60, (int)floor($baseCooldown / 2)),
            'info'     => $baseCooldown * 2,
            default    => $baseCooldown,
        };

        $file = self::stateFilePath($incidentKey);
        $now  = time();
        $prev = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;

        if (is_array($prev) && ($now - (int)($prev['last_sent_at'] ?? 0)) < $cooldown) {
            $prev['suppressed_count'] = (int)($prev['suppressed_count'] ?? 0) + 1;
            @file_put_contents($file, json_encode($prev), LOCK_EX);
            return false;
        }

        @file_put_contents($file, json_encode([
            'active'           => true,
            'component'        => $component,
            'event'            => $event,
            'severity'         => $sev,
            'last_sent_at'     => $now,
            'suppressed_count' => 0,
        ]), LOCK_EX);
        return true;
    }
}
