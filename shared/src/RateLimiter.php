<?php
declare(strict_types=1);

namespace App;

final class RateLimiter
{
    public static function hit(string $identifier, string $action, int $maxAttempts, int $windowSeconds): bool
    {
        $db = Database::connect();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT id, attempts, window_start FROM rate_limits WHERE identifier = ? AND action = ? FOR UPDATE");
            $stmt->execute([$identifier, $action]);
            $row = $stmt->fetch();
            $now = time();

            if (!$row) {
                $db->prepare("INSERT INTO rate_limits (identifier, action, attempts, window_start) VALUES (?, ?, 1, NOW())")
                   ->execute([$identifier, $action]);
                $db->commit();
                return true;
            }
            $windowStart = strtotime($row['window_start']);
            if (($now - $windowStart) > $windowSeconds) {
                $db->prepare("UPDATE rate_limits SET attempts = 1, window_start = NOW() WHERE id = ?")
                   ->execute([$row['id']]);
                $db->commit();
                return true;
            }
            if ((int)$row['attempts'] >= $maxAttempts) {
                $db->rollBack();
                return false;
            }
            $db->prepare("UPDATE rate_limits SET attempts = attempts + 1 WHERE id = ?")->execute([$row['id']]);
            $db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('RateLimiter DB fallback (' . $action . '): ' . $e->getMessage());
            return self::hitFileFallback($identifier, $action, $maxAttempts, $windowSeconds);
        }
    }

    private static function hitFileFallback(string $identifier, string $action, int $maxAttempts, int $windowSeconds): bool
    {
        $file = sys_get_temp_dir() . '/il_rl_' . hash('sha256', $action . '|' . $identifier) . '.json';
        $fp = @fopen($file, 'c+');
        if (!$fp) {
            return false;
        }
        try {
            if (!@flock($fp, LOCK_EX)) {
                return false;
            }
            $raw = stream_get_contents($fp);
            $data = $raw ? (json_decode($raw, true) ?: []) : [];
            $now = time();
            $start = (int)($data['window_start'] ?? 0);
            $attempts = (int)($data['attempts'] ?? 0);

            if ($start === 0 || ($now - $start) > $windowSeconds) {
                $data = ['window_start' => $now, 'attempts' => 1];
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, json_encode($data));
                return true;
            }
            if ($attempts >= $maxAttempts) {
                return false;
            }
            $data['attempts'] = $attempts + 1;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data));
            return true;
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    public static function clear(string $identifier, string $action): void
    {
        Database::connect()
            ->prepare("DELETE FROM rate_limits WHERE identifier = ? AND action = ?")
            ->execute([$identifier, $action]);
    }
}