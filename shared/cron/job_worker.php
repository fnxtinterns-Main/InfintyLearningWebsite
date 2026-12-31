<?php
declare(strict_types=1);

/**
 * Background Job Worker (#21)
 * Run via cron every minute or supervisor: php shared/cron/job_worker.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once dirname(__DIR__) . '/config/constants.php';
require_once dirname(__DIR__) . '/src/autoload.php';

use App\{JobQueue, Mailer, ErrorMonitor};

$running = true;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$running): void { $running = false; });
    pcntl_signal(SIGINT, static function () use (&$running): void { $running = false; });
}

$logDir = dirname(__DIR__) . '/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0755, true);
}
$lockFp = @fopen($logDir . '/job_worker.lock', 'c');
if (!$lockFp || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
    if ($lockFp) {
        @fclose($lockFp);
    }
    echo "[" . gmdate('c') . "] Another job_worker instance is already running.\n";
    exit(0);
}

$workerId = gethostname() . ':' . getmypid();
$processed = 0;
$maxPerRun = 50;

try {
while ($running && $processed < $maxPerRun) {
    $job = JobQueue::claimNext($workerId);
    if (!$job) break;

    $jobId = (int)$job['id'];
    $payload = json_decode((string)$job['payload_json'], true) ?: [];

    try {
        switch ($job['job_type']) {
            case 'email_send':
                $sent = Mailer::send(
                    (string)($payload['to'] ?? ''),
                    (string)($payload['subject'] ?? ''),
                    (string)($payload['html'] ?? ''),
                    (string)($payload['to_name'] ?? '')
                );
                if (!$sent) {
                    throw new \RuntimeException('Email delivery failed (Mailer::send returned false).');
                }
                break;
            case 'fnx_broadcast_notice':
                \App\FutureNxt\EmailNotifier::broadcastNotice((int)($payload['notice_id'] ?? 0));
                break;
            default:
                throw new \RuntimeException('Unknown job type: ' . $job['job_type']);
        }
        JobQueue::markCompleted($jobId);
    } catch (\Throwable $e) {
        ErrorMonitor::report($e);
        JobQueue::markFailed($jobId, (int)$job['attempts'], (int)$job['max_attempts'], $e->getMessage());
    }
    $processed++;
}
} finally {
    @flock($lockFp, LOCK_UN);
    @fclose($lockFp);
}

echo "[" . gmdate('c') . "] Processed {$processed} background job(s).\n";
