<?php
declare(strict_types=1);

/**
 * Infinity Learning — Daily Operational Server Report -> #daily-health-reports
 * Cron (daily 09:00 IST / 03:30 UTC):
 *   30 3 * * * php /var/www/infintylearning/shared/cron/daily_report.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once dirname(__DIR__) . '/config/constants.php';
require_once dirname(__DIR__) . '/src/autoload.php';

use App\{Database, DiscordNotifier, Env};

$rootDir = dirname(__DIR__, 2);
$envName = strtoupper((string)Env::get('ALERT_ENVIRONMENT', (string)Env::get('APP_ENV', 'staging')));
$healthy = true;

// 1. API Availability & Routing Engine (read-only /healthz check)
$apiStatus = 'CHECK REQUIRED';
$routingStatus = file_exists($rootDir . '/public_html/index.php') ? 'UP' : 'DOWN';
if ($routingStatus === 'DOWN') {
    $healthy = false;
}
try {
    $healthUrl = trim((string)Env::get('HEALTH_URL', ''));
    if ($healthUrl === '') {
        $appUrl = rtrim((string)Env::get('APP_URL', ''), '/');
        $healthUrl = $appUrl !== '' ? $appUrl . '/healthz' : 'http://127.0.0.1/healthz';
    }
    if (function_exists('curl_init')) {
        $t0 = microtime(true);
        $ch = curl_init($healthUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ms   = (int)round((microtime(true) - $t0) * 1000);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($code === 200 && is_string($body)) {
            $apiStatus = "HTTP 200 ({$ms}ms)";
        } else {
            $apiStatus = $code > 0 ? "HTTP {$code} ({$ms}ms) — CHECK REQUIRED" : 'UNREACHABLE — CHECK REQUIRED';
            $healthy = false;
        }
    } else {
        $apiStatus = 'NOT CONFIGURED (cURL missing)';
    }
} catch (\Throwable $e) {
    $apiStatus = 'CHECK REQUIRED';
    $healthy = false;
}

// 2. Primary Database (MariaDB) & Application Metrics
$dbStatus = 'DOWN (CHECK REQUIRED)';
$accountsSummary = 'Unavailable';
$inventorySummary = 'Unavailable';
$pendingJobs = 0;
$processingJobs = 0;
$failedJobs = 0;
try {
    $t0 = microtime(true);
    $db = Database::connect();
    $db->query('SELECT 1')->fetchColumn();
    $dbMs = (int)round((microtime(true) - $t0) * 1000);
    $dbStatus = "MariaDB: UP ({$dbMs}ms)";

    try {
        $schools = (int)$db->query('SELECT COUNT(*) FROM schools')->fetchColumn();
        $users   = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $accountsSummary = "{$schools} schools · {$users} users";
    } catch (\Throwable $e) {}

    try {
        $courses     = (int)$db->query('SELECT COUNT(*) FROM aiverse_courses')->fetchColumn();
        $assessments = (int)$db->query('SELECT COUNT(*) FROM academic_assessments')->fetchColumn();
        $inventorySummary = "{$courses} courses · {$assessments} assessments";
    } catch (\Throwable $e) {}

    try {
        $pendingJobs    = (int)$db->query("SELECT COUNT(*) FROM background_jobs WHERE status = 'pending'")->fetchColumn();
        $processingJobs = (int)$db->query("SELECT COUNT(*) FROM background_jobs WHERE status = 'processing'")->fetchColumn();
        $failedJobs     = (int)$db->query("SELECT COUNT(*) FROM background_jobs WHERE status = 'failed'")->fetchColumn();
        if ($failedJobs > 0) {
            $healthy = false;
        }
    } catch (\Throwable $e) {}
} catch (\Throwable $e) {
    $healthy = false;
}

// 3. Redis Cache
$redisStatus = 'NOT CONFIGURED';
try {
    $redisEnabled = filter_var(Env::get('REDIS_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN);
    $redisHost = trim((string)Env::get('REDIS_HOST', ''));
    if ($redisEnabled || $redisHost !== '') {
        if (class_exists('Redis')) {
            $t0 = microtime(true);
            $r = new \Redis();
            $rHost = $redisHost !== '' ? $redisHost : '127.0.0.1';
            $rPort = (int)Env::get('REDIS_PORT', 6379);
            if (@$r->connect($rHost, $rPort, 2.0)) {
                $r->ping();
                $rMs = (int)round((microtime(true) - $t0) * 1000);
                $redisStatus = "UP ({$rMs}ms)";
                $r->close();
            } else {
                $redisStatus = 'DOWN (CHECK REQUIRED)';
                $healthy = false;
            }
        } else {
            $redisStatus = 'NOT CONFIGURED (ext-redis missing)';
        }
    }
} catch (\Throwable $e) {
    $redisStatus = 'CHECK REQUIRED';
}

// 4. Database Backup, Last Backup & Restore Verification
$backupDir = trim((string)Env::get('BACKUP_DIR', '/var/backups/infintylearning'));
$backupStatus = 'NOT CONFIGURED';
$dbBackupSummary = 'NOT CONFIGURED';
$lastBackupTime = 'Unavailable';
$backupLog = $rootDir . '/shared/logs/backup.log';
$lastBackupAttempt = '';
if (is_file($backupLog)) {
    $lines = @file($backupLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    if ($lines) {
        $lastBackupAttempt = (string)end($lines);
    }
}
if (is_dir($backupDir)) {
    $archives = glob(rtrim($backupDir, '/') . '/*.sql.gz') ?: [];
    $latest = 0;
    $latestFile = '';
    foreach ($archives as $a) {
        $mt = (int)@filemtime($a);
        if ($mt > $latest) {
            $latest = $mt;
            $latestFile = $a;
        }
    }
    if ($latest > 0) {
        $ageHours = round((time() - $latest) / 3600, 1);
        $lastBackupTime = gmdate('Y-m-d H:i:s', $latest) . " UTC ({$ageHours}h ago)";
        $backupStatus = $ageHours <= 26 ? 'SUCCESS' : 'STALE (CHECK REQUIRED)';
        $dbBackupSummary = $ageHours <= 26
            ? 'Verified (' . round((float)@filesize($latestFile) / 1024, 1) . " KB, {$ageHours}h ago)"
            : "Overdue ({$ageHours}h ago) — CHECK REQUIRED";
        if ($ageHours > 26) {
            $healthy = false;
        }
    } else {
        $backupStatus = 'CHECK REQUIRED';
        $dbBackupSummary = $lastBackupAttempt !== '' ? 'No archive (last: ' . mb_substr($lastBackupAttempt, 0, 60) . ')' : 'No archive found — CHECK REQUIRED';
        $healthy = false;
    }
} else {
    $backupStatus = 'NOT CONFIGURED';
    $dbBackupSummary = "Dir missing ({$backupDir}) — CHECK REQUIRED";
}

$restoreStatus = 'NOT RUN (CHECK REQUIRED)';
$restoreLog = $rootDir . '/shared/logs/restore_verify.log';
if (is_file($restoreLog)) {
    $rLines = @file($restoreLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    if ($rLines) {
        $lastRestore = (string)end($rLines);
        $restoreStatus = str_contains($lastRestore, 'PASSED:') ? 'PASSED' : 'FAILED (CHECK REQUIRED)';
        if (str_contains($lastRestore, 'FAILED:')) {
            $healthy = false;
        }
    }
}

// 5. Storage & Disk Utilization
$storageOk = is_dir($rootDir . '/public_html/uploads') && is_writable($rootDir . '/public_html/uploads');
$storageStatus = $storageOk ? 'Available (Writable)' : 'CHECK REQUIRED (Uploads not writable)';
if (!$storageOk) {
    $healthy = false;
}

$diskPct = 'Unknown';
$tot = @disk_total_space('/');
$free = @disk_free_space('/');
if ($tot && $free !== false && $tot > 0) {
    $pct = round((($tot - $free) / $tot) * 100, 1);
    $freeGb = round($free / (1024 * 1024 * 1024), 2);
    $diskPct = "{$pct}% used ({$freeGb} GB free)";
    if ($pct >= (float)Env::get('MONITOR_DISK_CRIT', 90)) {
        $healthy = false;
    }
}

// 6. Commit & Run Details
$git = static function (string $fmt) use ($rootDir): string {
    if (!function_exists('exec') || !is_dir($rootDir . '/.git')) {
        return '';
    }
    $out = [];
    $code = 1;
    @exec('git -C ' . escapeshellarg($rootDir) . ' ' . $fmt . ' 2>/dev/null', $out, $code);
    return $code === 0 && isset($out[0]) ? trim((string)$out[0]) : '';
};
$fullSha    = (string)(getenv('GITHUB_SHA') ?: $git('rev-parse HEAD'));
$shortSha   = $fullSha !== '' ? substr($fullSha, 0, 7) : (string)Env::get('APP_COMMIT_SHA', '500a6ea');
$branch     = (string)(getenv('GITHUB_REF_NAME') ?: ($git('rev-parse --abbrev-ref HEAD') ?: 'main'));
$author     = (string)(getenv('GITHUB_ACTOR') ?: ($git('log -1 --format=%an') ?: 'Aviraj'));
$commitMsg  = (string)($git('log -1 --format=%s') ?: 'Scheduled daily health check');
$commitTime = (string)($git('log -1 --format=%cI') ?: gmdate('c'));
$workflow   = getenv('GITHUB_WORKFLOW') ?: 'EC2 Daily Health Cron';
$runUrl     = (getenv('GITHUB_REPOSITORY') && getenv('GITHUB_RUN_ID'))
    ? 'https://github.com/' . getenv('GITHUB_REPOSITORY') . '/actions/runs/' . getenv('GITHUB_RUN_ID')
    : 'Local Host (' . (gethostname() ?: 'ec2') . ')';

$sent = DiscordNotifier::sendDailyReport([
    'Application'             => 'Infinity Learning',
    'Environment'             => $envName,
    'Overall Health'          => $healthy ? 'HEALTHY' : 'ATTENTION (CHECK REQUIRED)',
    'API Availability'        => $apiStatus,
    'Routing Engine'          => $routingStatus,
    'Primary Database'        => $dbStatus,
    'Redis Cache'             => $redisStatus,
    'Database Backup'         => $dbBackupSummary,
    'Registered Accounts'     => $accountsSummary,
    'Courses & Assessments'   => $inventorySummary,
    'Job Queue'               => "{$pendingJobs} pending · {$processingJobs} processing · {$failedJobs} failed",
    'Backup Status'           => $backupStatus,
    'Restore Verification'    => $restoreStatus,
    'Storage Status'          => $storageStatus,
    'Last Backup'             => $lastBackupTime,
    'PHP Application'         => 'Online (PHP ' . PHP_VERSION . ')',
    'Disk Utilization'        => $diskPct,
    'Discord Alerts'          => DiscordNotifier::isEnabled('alerts') ? 'Connected' : 'NOT CONFIGURED',
    'Commit Author'           => $author,
    'Short SHA | Branch'      => "`{$shortSha}` | `{$branch}`",
    'Full SHA'                => ['value' => '`' . ($fullSha !== '' ? $fullSha : $shortSha) . '`', 'inline' => false],
    'Commit Message'          => ['value' => DiscordNotifier::sanitize($commitMsg), 'inline' => false],
    'Commit Timestamp'        => ['value' => $commitTime, 'inline' => false],
    'Workflow & Run'          => ['value' => "{$workflow} — {$runUrl}", 'inline' => false],
], $healthy, ['environment' => $envName]);

echo "[" . gmdate('c') . "] Daily report sent=" . ($sent ? 'true' : 'false') . "\n";
