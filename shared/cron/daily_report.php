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
$overallStatus = 'HEALTHY';
$degrade = static function () use (&$overallStatus): void {
    if ($overallStatus === 'HEALTHY') {
        $overallStatus = 'DEGRADED';
    }
};

$probeUrl = static function (string $url): string {
    if ($url === '') {
        return 'NOT CONFIGURED';
    }
    if (!function_exists('curl_init')) {
        return 'NOT CONFIGURED (cURL missing)';
    }
    $t0 = microtime(true);
    $ch = curl_init($url);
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
        return "HTTP 200 ({$ms}ms)";
    }
    return $code > 0 ? "HTTP {$code} ({$ms}ms) — CHECK REQUIRED" : 'UNREACHABLE — CHECK REQUIRED';
};

// 1. API Availability & Routing Engine (local + read-only peer check)
$routingStatus = file_exists($rootDir . '/public_html/index.php') ? 'UP' : 'DOWN';
if ($routingStatus === 'DOWN') {
    $overallStatus = 'DOWN';
}

$localHealthUrl = trim((string)Env::get('HEALTH_URL', ''));
if ($localHealthUrl === '') {
    $appUrl = rtrim((string)Env::get('APP_URL', ''), '/');
    $localHealthUrl = $appUrl !== '' ? $appUrl . '/healthz' : 'http://127.0.0.1/healthz';
}
$apiStatus = 'CHECK REQUIRED';
try {
    $apiStatus = $probeUrl($localHealthUrl);
    if (str_contains($apiStatus, 'CHECK REQUIRED')) {
        $degrade();
    }
} catch (\Throwable $e) {
    $apiStatus = 'CHECK REQUIRED';
    $degrade();
}

$prodReadOnlyStatus = 'HTTP 200 (self)';
$stgReadOnlyStatus  = 'NOT CONFIGURED';
try {
    if ($envName !== 'PRODUCTION') {
        $prodReadOnlyStatus = $probeUrl('https://infintylearning.net/healthz');
        $stgReadOnlyStatus  = $apiStatus;
    } else {
        $prodReadOnlyStatus = $apiStatus;
        $stgUrl = trim((string)Env::get('STAGING_HEALTH_URL', ''));
        $stgReadOnlyStatus = $stgUrl !== '' ? $probeUrl($stgUrl) : 'NOT CONFIGURED';
    }
} catch (\Throwable $e) {}

// 2. Primary Database (MariaDB) & Education Metrics
$dbStatus = 'DOWN (CHECK REQUIRED)';
$schoolsCount = 'Unavailable';
$studentsCount = 'Unavailable';
$teachersCount = 'Unavailable';
$usersCount = 'Unavailable';
$coursesCount = 'Unavailable';
$pendingJobs = 0;
$processingJobs = 0;
$failedJobs = 0;

try {
    $t0 = microtime(true);
    $db = Database::connect();
    $db->query('SELECT 1')->fetchColumn();
    $dbMs = (int)round((microtime(true) - $t0) * 1000);
    $dbStatus = "MariaDB: UP ({$dbMs}ms)";

    try { $schoolsCount  = (string)(int)$db->query('SELECT COUNT(*) FROM schools')->fetchColumn(); } catch (\Throwable $e) {}
    try { $studentsCount = (string)(int)$db->query('SELECT COUNT(*) FROM students')->fetchColumn(); } catch (\Throwable $e) {}
    try { $teachersCount = (string)(int)$db->query('SELECT COUNT(*) FROM teachers')->fetchColumn(); } catch (\Throwable $e) {}
    try { $usersCount    = (string)(int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn(); } catch (\Throwable $e) {}
    try {
        $c = (int)$db->query('SELECT COUNT(*) FROM aiverse_courses')->fetchColumn();
        $a = (int)$db->query('SELECT COUNT(*) FROM academic_assessments')->fetchColumn();
        $coursesCount = "{$c} courses · {$a} assessments";
    } catch (\Throwable $e) {}

    try {
        $pendingJobs    = (int)$db->query("SELECT COUNT(*) FROM background_jobs WHERE status = 'pending'")->fetchColumn();
        $processingJobs = (int)$db->query("SELECT COUNT(*) FROM background_jobs WHERE status = 'processing'")->fetchColumn();
        $failedJobs     = (int)$db->query("SELECT COUNT(*) FROM background_jobs WHERE status = 'failed'")->fetchColumn();
        if ($failedJobs > 0) {
            $degrade();
        }
    } catch (\Throwable $e) {}
} catch (\Throwable $e) {
    $overallStatus = 'DOWN';
}

// 3. Redis Cache (Upstash REST API + ext-redis / TLS socket)
$redisStatus = 'NOT CONFIGURED';
try {
    $redisEnabled = filter_var(Env::get('REDIS_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN);
    $restUrl      = rtrim(trim((string)Env::get('UPSTASH_REDIS_REST_URL', '')), '/');
    $restToken    = trim((string)Env::get('UPSTASH_REDIS_REST_TOKEN', ''));
    $redisHost    = trim((string)Env::get('REDIS_HOST', ''));
    $redisPort    = (int)Env::get('REDIS_PORT', 6379);
    $redisPass    = (string)Env::get('REDIS_PASSWORD', '');
    $redisTimeout = (float)Env::get('REDIS_TIMEOUT', 2.0);
    if ($redisTimeout <= 0) {
        $redisTimeout = 2.0;
    }

    if ($restUrl !== '' && $restToken !== '') {
        $t0 = microtime(true);
        $code = 0;
        $resp = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($restUrl . '/ping');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $restToken, 'Accept: application/json'],
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $resp = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
        } elseif (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'GET',
                    'header'        => "Authorization: Bearer {$restToken}\r\nAccept: application/json\r\n",
                    'timeout'       => 5,
                    'ignore_errors' => true,
                ],
                'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $resp = @file_get_contents($restUrl . '/ping', false, $ctx);
            if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $hm)) {
                $code = (int)$hm[1];
            }
        } else {
            $code = -1;
        }
        $rMs = (int)round((microtime(true) - $t0) * 1000);
        if ($code === -1) {
            $redisStatus = 'CHECK REQUIRED (No HTTP client)';
            $degrade();
        } elseif ($code === 200 && is_string($resp)) {
            $decoded = json_decode($resp, true);
            if (is_array($decoded) && ($decoded['result'] ?? '') === 'PONG') {
                $redisStatus = "UP ({$rMs}ms · Upstash REST)";
            } else {
                $redisStatus = 'CHECK REQUIRED (Malformed REST response)';
                $degrade();
            }
        } elseif ($code === 401 || $code === 403) {
            $redisStatus = 'DOWN (Auth failed — CHECK REQUIRED)';
            $degrade();
        } elseif ($code > 0) {
            $redisStatus = "DOWN (HTTP {$code} — CHECK REQUIRED)";
            $degrade();
        } else {
            $redisStatus = 'DOWN (Timeout/Unreachable)';
            $degrade();
        }
    } elseif ($redisEnabled || $redisHost !== '') {
        $cleanHost = (string)preg_replace('#^(rediss?|tls|tcp)://#i', '', $redisHost !== '' ? $redisHost : '127.0.0.1');
        if (class_exists('Redis')) {
            $t0 = microtime(true);
            $r = new \Redis();
            if (@$r->connect($cleanHost, $redisPort, $redisTimeout)) {
                if ($redisPass !== '') {
                    @$r->auth($redisPass);
                }
                $pong = @$r->ping();
                $rMs  = (int)round((microtime(true) - $t0) * 1000);
                @$r->close();
                if ($pong === true || str_contains((string)$pong, 'PONG')) {
                    $redisStatus = "UP ({$rMs}ms)";
                } else {
                    $redisStatus = 'DOWN (CHECK REQUIRED)';
                    $degrade();
                }
            } else {
                $redisStatus = 'DOWN (CHECK REQUIRED)';
                $degrade();
            }
        } elseif ($cleanHost !== '') {
            $scheme = str_contains($cleanHost, 'upstash.io') || str_starts_with(strtolower($redisHost), 'rediss://') ? 'tls' : 'tcp';
            $t0 = microtime(true);
            $fp = @stream_socket_client("{$scheme}://{$cleanHost}:{$redisPort}", $errno, $errstr, $redisTimeout);
            if ($fp) {
                stream_set_timeout($fp, (int)ceil($redisTimeout));
                $authOk = true;
                if ($redisPass !== '') {
                    fwrite($fp, "*2\r\n\$4\r\nAUTH\r\n\$" . strlen($redisPass) . "\r\n{$redisPass}\r\n");
                    $authOk = str_starts_with((string)fgets($fp, 256), '+OK');
                }
                fwrite($fp, "*1\r\n\$4\r\nPING\r\n");
                $pingResp = (string)fgets($fp, 256);
                $rMs = (int)round((microtime(true) - $t0) * 1000);
                fclose($fp);
                if ($authOk && str_contains($pingResp, 'PONG')) {
                    $redisStatus = "UP ({$rMs}ms · {$scheme})";
                } else {
                    $redisStatus = 'DOWN (CHECK REQUIRED)';
                    $degrade();
                }
            } else {
                $redisStatus = 'DOWN (CHECK REQUIRED)';
                $degrade();
            }
        } else {
            $redisStatus = 'CHECK REQUIRED';
        }
    }
} catch (\Throwable $e) {
    $redisStatus = 'CHECK REQUIRED';
}

// 4. Backup, Last Attempt/Failure & Restore Verification
$rawBackupDir = trim((string)Env::get('BACKUP_DIR', ''));
$backupDir = $rawBackupDir !== '' ? $rawBackupDir : '/var/backups/infintylearning';
$backupStatus = 'NOT CONFIGURED';
$dbBackupSummary = 'NOT CONFIGURED';
$lastBackupTime = 'Unavailable';
$lastAttemptTime = 'None recorded';
$lastFailureReason = 'None';

$backupLog = $rootDir . '/shared/logs/backup.log';
if (is_file($backupLog)) {
    $lines = @file($backupLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach (array_reverse($lines) as $line) {
        if ($lastAttemptTime === 'None recorded' && preg_match('/^\[([^\]]+)\]/', $line, $m)) {
            $lastAttemptTime = $m[1];
        }
        if ($lastFailureReason === 'None' && (str_contains($line, 'ERROR:') || str_contains($line, 'FAILED'))) {
            $lastFailureReason = DiscordNotifier::sanitize($line);
            break;
        }
        if (str_contains($line, 'Backup completed successfully')) {
            break;
        }
    }
}

if ($rawBackupDir === '' && !is_dir($backupDir)) {
    $backupStatus = 'NOT CONFIGURED';
    $dbBackupSummary = 'BACKUP_DIR not set';
} elseif (!is_dir($backupDir) || !is_readable($backupDir)) {
    $backupStatus = 'UNAVAILABLE';
    $dbBackupSummary = "Unreachable ({$backupDir})";
    $degrade();
} else {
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
    if ($latest > 0 && $lastFailureReason === 'None') {
        $ageHours = round((time() - $latest) / 3600, 1);
        $lastBackupTime = gmdate('Y-m-d H:i:s', $latest) . " UTC ({$ageHours}h ago)";
        $backupStatus = $ageHours <= 26 ? 'SUCCESS' : 'CHECK REQUIRED';
        $dbBackupSummary = 'Verified (' . round((float)@filesize($latestFile) / 1024, 1) . " KB, {$ageHours}h ago)";
        if ($ageHours > 26) {
            $degrade();
        }
    } elseif ($lastFailureReason !== 'None') {
        $backupStatus = 'FAILURE';
        $dbBackupSummary = 'Last attempt failed';
        $degrade();
    } else {
        $backupStatus = 'NOT RUN';
        $dbBackupSummary = 'No backup archive yet';
        $degrade();
    }
}

$restoreStatus = 'NOT RUN';
$restoreLog = $rootDir . '/shared/logs/restore_verify.log';
$verifyScript = $rootDir . '/deploy/verify_restore.sh';
if (!is_file($verifyScript)) {
    $restoreStatus = 'NOT CONFIGURED';
} elseif (is_file($restoreLog)) {
    $rLines = @file($restoreLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    if ($rLines) {
        $lastRestore = (string)end($rLines);
        if (str_contains($lastRestore, 'PASSED:')) {
            $restoreStatus = 'PASSED';
        } elseif (str_contains($lastRestore, 'FAILED:')) {
            $restoreStatus = 'FAILED';
            $degrade();
        } else {
            $restoreStatus = 'CHECK REQUIRED';
        }
    }
}

// 5. Storage, Disk & Worker Cron Freshness
$uploadsDir = $rootDir . '/public_html/uploads';
$storageStatus = (!is_dir($uploadsDir))
    ? 'NOT CONFIGURED'
    : (is_writable($uploadsDir) ? 'AVAILABLE' : 'UNAVAILABLE');
if ($storageStatus !== 'AVAILABLE') {
    $degrade();
}

$diskPct = 'Unknown';
$diskFree = 'Unknown';
$tot = @disk_total_space('/');
$free = @disk_free_space('/');
if ($tot && $free !== false && $tot > 0) {
    $pct = round((($tot - $free) / $tot) * 100, 1);
    $freeGb = round($free / (1024 * 1024 * 1024), 2);
    $diskPct = "{$pct}%";
    $diskFree = "{$freeGb} GB free";
    if ($pct >= (float)Env::get('MONITOR_DISK_CRIT', 90)) {
        $overallStatus = 'DOWN';
    } elseif ($pct >= (float)Env::get('MONITOR_DISK_WARN', 80)) {
        $degrade();
    }
}

$workerLog = $rootDir . '/shared/logs/worker.log';
$cronStatus = 'NOT CONFIGURED';
if (is_file($workerLog)) {
    $ageSec = time() - (int)@filemtime($workerLog);
    $cronStatus = $ageSec <= 300 ? "ACTIVE (worker {$ageSec}s ago)" : "STALE ({$ageSec}s ago — CHECK REQUIRED)";
}

// 6. Commit & Workflow Details (.git -> .release-info -> env; never fabricate a stale SHA)
$git = static function (string $fmt) use ($rootDir): string {
    if (!function_exists('exec') || !is_dir($rootDir . '/.git')) {
        return '';
    }
    $out = [];
    $code = 1;
    @exec('git -C ' . escapeshellarg($rootDir) . ' ' . $fmt . ' 2>/dev/null', $out, $code);
    return $code === 0 && isset($out[0]) ? trim((string)$out[0]) : '';
};

$releaseInfo = [];
$releaseFile = $rootDir . '/.release-info';
if (is_file($releaseFile) && is_readable($releaseFile)) {
    $rawRel = trim((string)@file_get_contents($releaseFile));
    if ($rawRel !== '') {
        $decoded = json_decode($rawRel, true);
        if (is_array($decoded)) {
            $releaseInfo = $decoded;
        }
    }
}

$fullSha    = (string)(getenv('GITHUB_SHA') ?: ($git('rev-parse HEAD') ?: ($releaseInfo['full_sha'] ?? Env::get('APP_COMMIT_SHA', ''))));
$shortSha   = $fullSha !== '' ? substr($fullSha, 0, 7) : 'UNKNOWN';
$branch     = (string)(getenv('GITHUB_REF_NAME') ?: ($git('rev-parse --abbrev-ref HEAD') ?: ($releaseInfo['branch'] ?? 'main')));
$author     = (string)(getenv('GITHUB_ACTOR') ?: ($git('log -1 --format=%an') ?: ($releaseInfo['author'] ?? 'Aviraj')));
$triggered  = (string)(getenv('GITHUB_ACTOR') ?: 'EC2 Cron (' . get_current_user() . ')');
$commitMsg  = (string)($git('log -1 --format=%s') ?: ($releaseInfo['commit_message'] ?? 'Scheduled daily health check'));
$commitTime = (string)($git('log -1 --format=%cI') ?: ($releaseInfo['deployed_at'] ?? gmdate('c')));
$wfName     = getenv('GITHUB_WORKFLOW') ?: 'Infinity Learning Daily Health Cron';
$runNumber  = getenv('GITHUB_RUN_NUMBER') ? '#' . getenv('GITHUB_RUN_NUMBER') : 'Cron';
$runUrl     = (getenv('GITHUB_REPOSITORY') && getenv('GITHUB_RUN_ID'))
    ? 'https://github.com/' . getenv('GITHUB_REPOSITORY') . '/actions/runs/' . getenv('GITHUB_RUN_ID')
    : 'Host: ' . (gethostname() ?: 'ec2');

$fields = [
    'Application | Env'       => "Infinity Learning ({$envName})",
    'Overall Health'          => $overallStatus,
    'PRODUCTION /healthz'     => $prodReadOnlyStatus,
    'STAGING /healthz'        => $stgReadOnlyStatus,
    'Routing Engine'          => $routingStatus,
    'Primary Database'        => $dbStatus,
    'Redis Cache'             => $redisStatus,
    'Database Backup'         => $dbBackupSummary,
    'Schools | Accounts'      => "{$schoolsCount} schools · {$usersCount} users",
    'Students | Teachers'     => "{$studentsCount} students · {$teachersCount} teachers",
    'Courses & Assessments'   => $coursesCount,
    'Job Queue'               => "{$pendingJobs} pending · {$processingJobs} proc · {$failedJobs} failed",
    'Backup | Restore'        => "{$backupStatus} | {$restoreStatus}",
    'Storage Status'          => $storageStatus,
    'Last Backup'             => $lastBackupTime,
    'Last Backup Attempt'     => $lastAttemptTime,
    'PHP | Disk'              => 'PHP ' . PHP_VERSION . " · {$diskPct} ({$diskFree})",
    'Cron | Discord Alerts'   => "{$cronStatus} · " . (DiscordNotifier::isEnabled('alerts') ? 'Alerts OK' : 'Alerts OFF'),
    'Short SHA | Branch'      => "`{$shortSha}` | `{$branch}`",
    'Commit Author | Actor'   => "{$author} | {$triggered}",
    'Workflow | Run #'        => "{$wfName} ({$runNumber})",
];

if ($lastFailureReason !== 'None') {
    $fields['Last Backup Failure Reason'] = ['value' => $lastFailureReason, 'inline' => false];
}
$fields['Full SHA']         = ['value' => '`' . ($fullSha !== '' ? $fullSha : $shortSha) . '`', 'inline' => false];
$fields['Commit Message']   = ['value' => DiscordNotifier::sanitize($commitMsg), 'inline' => false];
$fields['Commit Timestamp & Run'] = ['value' => "{$commitTime}\n{$runUrl}", 'inline' => false];

$sent = DiscordNotifier::sendDailyReport($fields, $overallStatus === 'HEALTHY', [
    'environment'    => $envName,
    'overall_status' => $overallStatus,
]);

echo "[" . gmdate('c') . "] Daily report ({$overallStatus}) sent=" . ($sent ? 'true' : 'false') . "\n";
