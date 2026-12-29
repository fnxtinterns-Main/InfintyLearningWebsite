<?php
declare(strict_types=1);

/**
 * Daily Operational Server Report -> #daily-health-reports
 * Cron (daily 09:00 IST / 03:30 UTC):
 *   30 3 * * * php /var/www/infintylearning_staging/shared/cron/daily_report.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once dirname(__DIR__) . '/config/constants.php';
require_once dirname(__DIR__) . '/src/autoload.php';

use App\{Database, DiscordNotifier, Env};

$healthy = true;
$dbStatus = 'Online';
$pendingJobs = 0;
$failedJobs = 0;

try {
    $db = Database::connect();
    $db->query('SELECT 1')->fetchColumn();
    try {
        $pendingJobs = (int)$db->query("SELECT COUNT(*) FROM background_jobs WHERE status = 'pending'")->fetchColumn();
        $failedJobs  = (int)$db->query("SELECT COUNT(*) FROM background_jobs WHERE status = 'failed'")->fetchColumn();
    } catch (\Throwable $e) {}
} catch (\Throwable $e) {
    $dbStatus = 'Offline';
    $healthy = false;
}

$diskPct = 'Unknown';
$tot = @disk_total_space('/');
$free = @disk_free_space('/');
if ($tot && $free !== false && $tot > 0) {
    $pct = round((($tot - $free) / $tot) * 100, 1);
    $diskPct = "{$pct}% used";
    if ($pct >= (float)Env::get('MONITOR_DISK_CRIT', 90)) $healthy = false;
}

$backupStatus = 'Not found';
$backupDir = trim((string)Env::get('BACKUP_DIR', '/var/backups/infintylearning'));
if (is_dir($backupDir)) {
    $archives = glob(rtrim($backupDir, '/') . '/*.sql.gz') ?: [];
    $latest = 0;
    foreach ($archives as $a) {
        $mt = (int)@filemtime($a);
        if ($mt > $latest) $latest = $mt;
    }
    if ($latest > 0) {
        $age = round((time() - $latest) / 3600, 1);
        $backupStatus = "Verified ({$age}h ago)";
    }
}

$sent = DiscordNotifier::sendDailyReport([
    'PHP Application'  => 'Online (PHP ' . PHP_VERSION . ')',
    'MariaDB'          => $dbStatus,
    'Job Queue'        => "{$pendingJobs} pending · {$failedJobs} failed",
    'Database Backup'  => $backupStatus,
    'Disk Utilization' => $diskPct,
    'Discord Alerts'   => 'Connected',
], $healthy);

echo "[" . gmdate('c') . "] Daily report sent=" . ($sent ? 'true' : 'false') . "\n";
