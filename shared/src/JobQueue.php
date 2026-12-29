<?php
declare(strict_types=1);

namespace App;

/**
 * Lightweight MySQL-backed background job queue with locking & exponential backoff (#21).
 */
final class JobQueue
{
    public static function ensureTable(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        Database::connect()->exec("
            CREATE TABLE IF NOT EXISTS background_jobs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                job_type VARCHAR(80) NOT NULL,
                payload_json LONGTEXT NOT NULL,
                status ENUM('pending','processing','completed','failed') NOT NULL DEFAULT 'pending',
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 5,
                available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                locked_by VARCHAR(64) DEFAULT NULL,
                locked_at DATETIME DEFAULT NULL,
                last_error TEXT DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_bg_status_avail (status, available_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    public static function push(string $jobType, array $payload, int $maxAttempts = 5): int
    {
        self::ensureTable();
        $db = Database::connect();
        $stmt = $db->prepare("INSERT INTO background_jobs (job_type, payload_json, max_attempts) VALUES (?, ?, ?)");
        $stmt->execute([$jobType, json_encode($payload, JSON_UNESCAPED_SLASHES), max(1, $maxAttempts)]);
        return (int)$db->lastInsertId();
    }

    public static function recoverStaleJobs(int $staleSeconds = 300): int
    {
        self::ensureTable();
        $db = Database::connect();
        $s1 = $db->prepare("
            UPDATE background_jobs
            SET status = 'failed', locked_by = NULL, last_error = 'Worker timed out or crashed at max attempts'
            WHERE status = 'processing' AND locked_at < DATE_SUB(NOW(), INTERVAL ? SECOND) AND attempts >= max_attempts
        ");
        $s1->execute([max(60, $staleSeconds)]);

        $s2 = $db->prepare("
            UPDATE background_jobs
            SET status = 'pending', locked_by = NULL, available_at = NOW(), last_error = 'Recovered from stale worker lock'
            WHERE status = 'processing' AND locked_at < DATE_SUB(NOW(), INTERVAL ? SECOND) AND attempts < max_attempts
        ");
        $s2->execute([max(60, $staleSeconds)]);
        $recovered = $s1->rowCount() + $s2->rowCount();
        if ($s1->rowCount() > 0) {
            DiscordNotifier::sendAlert('JobQueue', 'error', 'Stuck background jobs exceeded max attempts', $s1->rowCount() . ' job(s) marked failed after stale lock timeout.', 'Failed', 'job:stale_failed');
        }
        return $recovered;
    }

    public static function claimNext(string $workerId): ?array
    {
        self::ensureTable();
        self::recoverStaleJobs();
        $db = Database::connect();
        $db->beginTransaction();
        try {
            try {
                $stmt = $db->prepare("
                    SELECT * FROM background_jobs
                    WHERE status = 'pending' AND available_at <= NOW()
                    ORDER BY id ASC
                    LIMIT 1
                    FOR UPDATE SKIP LOCKED
                ");
                $stmt->execute();
            } catch (\Throwable $skipErr) {
                $stmt = $db->prepare("
                    SELECT * FROM background_jobs
                    WHERE status = 'pending' AND available_at <= NOW()
                    ORDER BY id ASC
                    LIMIT 1
                    FOR UPDATE
                ");
                $stmt->execute();
            }
            $job = $stmt->fetch();
            if (!$job) {
                $db->commit();
                return null;
            }
            $db->prepare("
                UPDATE background_jobs
                SET status = 'processing', locked_by = ?, locked_at = NOW(), attempts = attempts + 1
                WHERE id = ?
            ")->execute([$workerId, (int)$job['id']]);
            $db->commit();
            $job['attempts'] = (int)$job['attempts'] + 1;
            return $job;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function markCompleted(int $jobId): void
    {
        Database::connect()
            ->prepare("UPDATE background_jobs SET status = 'completed', locked_by = NULL WHERE id = ?")
            ->execute([$jobId]);
    }

    public static function markFailed(int $jobId, int $attempts, int $maxAttempts, string $error): void
    {
        $db = Database::connect();
        if ($attempts >= $maxAttempts) {
            $db->prepare("UPDATE background_jobs SET status = 'failed', locked_by = NULL, last_error = ? WHERE id = ?")
               ->execute([substr($error, 0, 2000), $jobId]);
            DiscordNotifier::sendJobFailureAlert($jobId, 'background_job', $attempts, $error, true);
            return;
        }
        $delaySec = (int)(30 * (2 ** max(0, $attempts - 1)));
        $db->prepare("UPDATE background_jobs SET status = 'pending', locked_by = NULL, last_error = ?, available_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ?")
           ->execute([substr($error, 0, 2000), $delaySec, $jobId]);
        DiscordNotifier::sendJobFailureAlert($jobId, 'background_job', $attempts, $error, false);
    }
}
