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
            return true;
        }
    }

    public static function clear(string $identifier, string $action): void
    {
        Database::connect()
            ->prepare("DELETE FROM rate_limits WHERE identifier = ? AND action = ?")
            ->execute([$identifier, $action]);
    }
}