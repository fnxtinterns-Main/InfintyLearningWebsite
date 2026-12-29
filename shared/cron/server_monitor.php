<?php
declare(strict_types=1);

/**
 * Server Health & Resource Monitor (#5)
 * Cron (every 5 min): php /var/www/infintylearning_staging/shared/cron/server_monitor.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once dirname(__DIR__) . '/config/constants.php';
require_once dirname(__DIR__) . '/src/autoload.php';

use App\{Database, DiscordNotifier, Env, Helper};

$lockDir = BASE_PATH . '/storage/alerts';
if (!is_dir($lockDir)) @mkdir($lockDir, 0750, true);
$lockFp = @fopen($lockDir . '/server_monitor.lock', 'c');
if ($lockFp && !flock($lockFp, LOCK_EX | LOCK_NB)) {
    exit(0); // Avoid overlapping monitor runs
}

$cpuWarn   = (float)Env::get('MONITOR_CPU_WARN', 85);
$ramWarn   = (float)Env::get('MONITOR_RAM_WARN', 85);
$diskWarn  = (float)Env::get('MONITOR_DISK_WARN', 80);
$diskCrit  = (float)Env::get('MONITOR_DISK_CRIT', 90);
$bkMaxHrs  = (int)Env::get('MONITOR_BACKUP_MAX_AGE_HOURS', 26);

// 1. CPU Utilization
if (function_exists('sys_getloadavg') && is_readable('/proc/cpuinfo')) {
    $load = sys_getloadavg();
    $cores = max(1, substr_count((string)@file_get_contents('/proc/cpuinfo'), 'processor'));
    $cpuPct = round((($load[0] ?? 0.0) / $cores) * 100, 1);
    if ($cpuPct >= $cpuWarn) {
        DiscordNotifier::sendHealthAlert('CPU', 'warning', 'High CPU utilization', false, "Load: {$cpuPct}% ({$cores} cores)");
    } else {
        DiscordNotifier::sendHealthAlert('CPU', 'warning', 'CPU utilization normalized', true, "Current load: {$cpuPct}%");
    }
}

// 2. RAM Utilization
if (is_readable('/proc/meminfo')) {
    $memInfo = (string)@file_get_contents('/proc/meminfo');
    preg_match('/MemTotal:\s+(\d+)/', $memInfo, $mTot);
    preg_match('/MemAvailable:\s+(\d+)/', $memInfo, $mAvail);
    $tot = (float)($mTot[1] ?? 0);
    $avail = (float)($mAvail[1] ?? 0);
    if ($tot > 0) {
        $ramPct = round((($tot - $avail) / $tot) * 100, 1);
        if ($ramPct >= $ramWarn) {
            DiscordNotifier::sendHealthAlert('Memory', 'warning', 'High RAM utilization', false, "Used: {$ramPct}%");
        } else {
            DiscordNotifier::sendHealthAlert('Memory', 'warning', 'RAM utilization normalized', true, "Used: {$ramPct}%");
        }
    }
}

// 3. Disk Usage
$totDisk = @disk_total_space('/');
$freeDisk = @disk_free_space('/');
if ($totDisk && $freeDisk !== false && $totDisk > 0) {
    $usedPct = round((($totDisk - $freeDisk) / $totDisk) * 100, 1);
    if ($usedPct >= $diskCrit) {
        DiscordNotifier::sendHealthAlert('Disk', 'critical', 'Critical disk usage', false, "Root volume is {$usedPct}% full");
    } elseif ($usedPct >= $diskWarn) {
        DiscordNotifier::sendHealthAlert('Disk', 'warning', 'High disk usage', false, "Root volume is {$usedPct}% full");
    } else {
        DiscordNotifier::sendHealthAlert('Disk', 'warning', 'Disk usage normalized', true, "Root volume is {$usedPct}% full");
    }
}

// 4. MariaDB Connectivity & Stuck Jobs
try {
    $db = Database::connect();
    $ok = ((int)$db->query('SELECT 1')->fetchColumn() === 1);
    DiscordNotifier::sendHealthAlert('MariaDB', 'critical', $ok ? 'Database connection restored' : 'Database connection failed', $ok);

    try {
        $stuck = (int)$db->query("SELECT COUNT(*) FROM background_jobs WHERE status = 'processing' AND locked_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)")->fetchColumn();
        if ($stuck > 0) {
            DiscordNotifier::sendHealthAlert('JobQueue', 'warning', 'Stuck background jobs detected', false, "{$stuck} job(s) locked > 10 minutes");
        } else {
            DiscordNotifier::sendHealthAlert('JobQueue', 'warning', 'Background queue healthy', true);
        }
    } catch (\Throwable $e) {}
} catch (\Throwable $e) {
    DiscordNotifier::sendHealthAlert('MariaDB', 'critical', 'Database connection failed', false, 'Could not connect to MariaDB.');
}

// 5. Application Health Endpoint (when HEALTH_URL is configured)
$healthUrl = trim((string)Env::get('HEALTH_URL', ''));
if ($healthUrl !== '') {
    $body = Helper::curlGetWithRetry($healthUrl, [], 5, 1);
    $json = $body ? json_decode($body, true) : null;
    $healthy = is_array($json) && (($json['status'] ?? '') === 'ok');
    DiscordNotifier::sendHealthAlert('HTTP Health', 'critical', $healthy ? 'Application health restored' : 'Application health check failed', $healthy);
}

// 6. Backup Freshness
$backupDir = trim((string)Env::get('BACKUP_DIR', '/var/backups/infintylearning'));
if (is_dir($backupDir)) {
    $archives = glob(rtrim($backupDir, '/') . '/*.sql.gz') ?: [];
    $latestMtime = 0;
    foreach ($archives as $a) {
        $mt = (int)@filemtime($a);
        if ($mt > $latestMtime) $latestMtime = $mt;
    }
    $ageHours = $latestMtime > 0 ? round((time() - $latestMtime) / 3600, 1) : 9999;
    $fresh = ($latestMtime > 0 && $ageHours <= $bkMaxHrs);
    DiscordNotifier::sendHealthAlert('Backup Freshness', 'warning', $fresh ? 'Daily backup is fresh' : 'Daily backup overdue', $fresh, $latestMtime > 0 ? "Latest backup age: {$ageHours}h" : 'No backup archive found');
}

if ($lockFp) {
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
}
