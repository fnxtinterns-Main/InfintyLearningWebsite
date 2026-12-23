<?php
declare(strict_types=1);

namespace App;

use PDO;

final class SeasonBadges
{
    private static bool $bootstrapped = false;
    private static ?array $customCache = null;

    public const MILESTONES = [
        'first_quiz' => ['title' => 'Quiz Starter',    'desc' => 'Complete your 1st quiz',          'req_quizzes' => 1,  'req_points' => 0,    'color' => '#3B82F6', 'icon' => '🎯'],
        'quiz_5'     => ['title' => 'Quiz Explorer',   'desc' => 'Complete 5 quizzes',              'req_quizzes' => 5,  'req_points' => 0,    'color' => '#8B5CF6', 'icon' => '🧭'],
        'quiz_15'    => ['title' => 'Quiz Challenger', 'desc' => 'Complete 15 quizzes',             'req_quizzes' => 15, 'req_points' => 0,    'color' => '#EC4899', 'icon' => '⚡'],
        'pts_100'    => ['title' => 'Century Scorer',  'desc' => 'Accumulate 100+ season points',   'req_quizzes' => 0,  'req_points' => 100,  'color' => '#F59E0B', 'icon' => '🌟'],
        'pts_500'    => ['title' => '500 Club',        'desc' => 'Accumulate 500+ season points',   'req_quizzes' => 0,  'req_points' => 500,  'color' => '#F97316', 'icon' => '🔥'],
        'pts_1000'   => ['title' => 'Grand Master',    'desc' => 'Accumulate 1,000+ season points', 'req_quizzes' => 0,  'req_points' => 1000, 'color' => '#10B981', 'icon' => '👑'],
    ];

    public static function ensureSchema(): void
    {
        if (self::$bootstrapped) return;
        try {
            $db = Database::connect();
            $db->exec("
                CREATE TABLE IF NOT EXISTS `student_season_badges` (
                    `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `student_user_id` bigint(20) UNSIGNED NOT NULL,
                    `badge_key` varchar(64) NOT NULL,
                    `season_year` int(10) UNSIGNED DEFAULT NULL,
                    `equipped` tinyint(1) NOT NULL DEFAULT 0,
                    `awarded_at` datetime NOT NULL DEFAULT current_timestamp(),
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uk_ssb_user_badge` (`student_user_id`, `badge_key`),
                    KEY `idx_ssb_user` (`student_user_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                CREATE TABLE IF NOT EXISTS `custom_badges` (
                    `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `school_id` bigint(20) UNSIGNED NOT NULL,
                    `badge_key` varchar(64) NOT NULL,
                    `title` varchar(120) NOT NULL,
                    `description` varchar(255) DEFAULT '',
                    `image_url` varchar(255) NOT NULL,
                    `min_points` int(10) UNSIGNED NOT NULL DEFAULT 0,
                    `min_quizzes` int(10) UNSIGNED NOT NULL DEFAULT 0,
                    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uk_cb_key` (`badge_key`),
                    KEY `idx_cb_school` (`school_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            self::$bootstrapped = true;
        } catch (\Throwable $e) {
            // Ignore if DB not ready
        }
    }

    public static function getCustomBadges(?int $schoolId = null): array
    {
        self::ensureSchema();
        if (self::$customCache === null) {
            self::$customCache = [];
            try {
                $rows = Database::connect()->query("SELECT * FROM custom_badges ORDER BY id DESC")->fetchAll();
                foreach ($rows as $r) {
                    self::$customCache[(string)$r['badge_key']] = $r;
                }
            } catch (\Throwable $e) {}
        }
        if ($schoolId === null || $schoolId <= 0) {
            return self::$customCache;
        }
        return array_filter(self::$customCache, static fn($r) => (int)$r['school_id'] === $schoolId);
    }

    public static function saveCustomBadge(int $schoolId, string $title, string $desc, string $imageUrl, int $minPoints, int $minQuizzes): void
    {
        self::ensureSchema();
        $key = 'custom_' . bin2hex(random_bytes(5));
        $stmt = Database::connect()->prepare("
            INSERT INTO custom_badges (school_id, badge_key, title, description, image_url, min_points, min_quizzes)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$schoolId, $key, $title, $desc, $imageUrl, max(0, $minPoints), max(0, $minQuizzes)]);
        self::$customCache = null;
    }

    public static function deleteCustomBadge(int $id, int $schoolId): void
    {
        self::ensureSchema();
        $db = Database::connect();
        $row = $db->prepare("SELECT badge_key FROM custom_badges WHERE id = ? AND school_id = ? LIMIT 1");
        $row->execute([$id, $schoolId]);
        $key = $row->fetchColumn();
        if ($key) {
            $db->prepare("DELETE FROM student_season_badges WHERE badge_key = ?")->execute([$key]);
            $db->prepare("DELETE FROM custom_badges WHERE id = ? AND school_id = ?")->execute([$id, $schoolId]);
            self::$customCache = null;
        }
    }

    /**
     * Render flat-style SVG badge (or uploaded custom badge image).
     * Rank 1 = Diamond, Rank 2 = Ruby, Rank 3 = Emerald (with year ribbon at bottom).
     */
    public static function renderBadgeSvg(string $key, ?int $year = null, int $size = 56): string
    {
        $custom = self::getCustomBadges()[$key] ?? null;
        if ($custom && !empty($custom['image_url'])) {
            return '<img src="' . htmlspecialchars((string)$custom['image_url'], ENT_QUOTES, 'UTF-8')
                . '" alt="' . htmlspecialchars((string)$custom['title'], ENT_QUOTES, 'UTF-8')
                . '" style="width:' . $size . 'px; height:' . $size . 'px; object-fit:contain; border-radius:8px; display:inline-block;">';
        }
        if (preg_match('/^rank_([123])(?:_(\d{4}))?$/', $key, $m)) {
            $rank = (int)$m[1];
            $yr = $year ?: (!empty($m[2]) ? (int)$m[2] : (int)date('Y'));
            $themes = [
                1 => ['label' => '1st', 'gem' => '#38BDF8', 'gemDark' => '#0284C7', 'gemLight' => '#BAE6FD', 'ring' => '#F59E0B', 'ribbon' => '#0EA5E9', 'name' => 'Diamond'],
                2 => ['label' => '2nd', 'gem' => '#F43F5E', 'gemDark' => '#BE123C', 'gemLight' => '#FECDD3', 'ring' => '#CBD5E1', 'ribbon' => '#E11D48', 'name' => 'Ruby'],
                3 => ['label' => '3rd', 'gem' => '#10B981', 'gemDark' => '#047857', 'gemLight' => '#A7F3D0', 'ring' => '#D97706', 'ribbon' => '#059669', 'name' => 'Emerald'],
            ];
            $t = $themes[$rank];
            return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-label="' . $t['name'] . ' Rank ' . $rank . ' (' . $yr . ')">'
                . '<circle cx="32" cy="27" r="21" fill="' . $t['ring'] . '"/>'
                . '<circle cx="32" cy="27" r="17" fill="#FFFBEB"/>'
                . '<polygon points="32,12 45,22 39,40 25,40 19,22" fill="' . $t['gem'] . '"/>'
                . '<polygon points="32,12 45,22 32,25 19,22" fill="' . $t['gemLight'] . '"/>'
                . '<polygon points="32,25 45,22 39,40 32,40" fill="' . $t['gemDark'] . '" opacity="0.45"/>'
                . '<text x="32" y="33" text-anchor="middle" font-family="Plus Jakarta Sans,sans-serif" font-size="10" font-weight="800" fill="#FFFFFF">' . $t['label'] . '</text>'
                . '<rect x="12" y="45" width="40" height="14" rx="4" fill="' . $t['ribbon'] . '"/>'
                . '<text x="32" y="55" text-anchor="middle" font-family="JetBrains Mono,monospace" font-size="9" font-weight="800" fill="#FFFFFF">' . $yr . '</text>'
                . '</svg>';
        }

        $m = self::MILESTONES[$key] ?? ['color' => '#64748B', 'icon' => '🏅', 'title' => 'Badge'];
        return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" aria-label="' . htmlspecialchars($m['title'], ENT_QUOTES, 'UTF-8') . '">'
            . '<circle cx="32" cy="32" r="26" fill="' . $m['color'] . '" opacity="0.16"/>'
            . '<circle cx="32" cy="32" r="21" fill="' . $m['color'] . '"/>'
            . '<text x="32" y="39" text-anchor="middle" font-size="22">' . $m['icon'] . '</text>'
            . '</svg>';
    }

    public static function badgeMeta(string $key, ?int $year = null): array
    {
        if (preg_match('/^rank_([123])(?:_(\d{4}))?$/', $key, $m)) {
            $rank = (int)$m[1];
            $yr = $year ?: (!empty($m[2]) ? (int)$m[2] : (int)date('Y'));
            $names = [1 => 'Diamond Rank 1', 2 => 'Ruby Rank 2', 3 => 'Emerald Rank 3'];
            return [
                'key'   => $key,
                'title' => $names[$rank] . ' (' . $yr . ')',
                'desc'  => 'Finished #' . $rank . ' on the ' . $yr . ' Season Leaderboard',
                'year'  => $yr,
                'rank'  => $rank,
            ];
        }
        $custom = self::getCustomBadges()[$key] ?? null;
        if ($custom) {
            return [
                'key'   => $key,
                'title' => (string)$custom['title'],
                'desc'  => (string)($custom['description'] ?: ('Unlock at ' . (int)$custom['min_quizzes'] . ' quizzes & ' . (int)$custom['min_points'] . ' pts')),
                'year'  => null,
                'rank'  => null,
            ];
        }
        $m = self::MILESTONES[$key] ?? ['title' => $key, 'desc' => ''];
        return ['key' => $key, 'title' => $m['title'], 'desc' => $m['desc'], 'year' => null, 'rank' => null];
    }

    /**
     * Sync Top 3 season rank badges for all completed past calendar years (< current year).
     */
    public static function syncPastSeasonRankBadges(int $schoolId): void
    {
        self::ensureSchema();
        $db = Database::connect();
        $curYear = (int)date('Y');
        try {
            $years = $db->prepare("
                SELECT DISTINCT YEAR(sub.submitted_at) AS yr
                FROM assessment_submissions sub
                JOIN academic_assessments aa ON aa.id = sub.assessment_id
                LEFT JOIN aiverse_courses c ON c.id = aa.course_id
                WHERE (aa.school_id = ? OR c.school_id = ?)
                  AND sub.status IN ('submitted','evaluated','late')
                  AND sub.submitted_at IS NOT NULL
                  AND YEAR(sub.submitted_at) < ?
            ");
            $years->execute([$schoolId, $schoolId, $curYear]);
            $pastYears = array_map('intval', $years->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if (empty($pastYears)) return;

            $topStmt = $db->prepare("
                SELECT sub.student_user_id, ROUND(SUM(COALESCE(sub.score_obtained, 0)), 1) AS pts
                FROM assessment_submissions sub
                JOIN academic_assessments aa ON aa.id = sub.assessment_id
                LEFT JOIN aiverse_courses c ON c.id = aa.course_id
                WHERE (aa.school_id = ? OR c.school_id = ?)
                  AND sub.status IN ('submitted','evaluated','late')
                  AND YEAR(sub.submitted_at) = ?
                GROUP BY sub.student_user_id
                HAVING pts > 0
                ORDER BY pts DESC, COUNT(DISTINCT sub.assessment_id) DESC
                LIMIT 3
            ");
            $ins = $db->prepare("
                INSERT IGNORE INTO student_season_badges (student_user_id, badge_key, season_year)
                VALUES (?, ?, ?)
            ");
            foreach ($pastYears as $yr) {
                $topStmt->execute([$schoolId, $schoolId, $yr]);
                $winners = $topStmt->fetchAll();
                foreach ($winners as $idx => $w) {
                    $rank = $idx + 1;
                    $ins->execute([(int)$w['student_user_id'], "rank_{$rank}_{$yr}", $yr]);
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }
    }

    /**
     * Get ranked list of students for a calendar year (Jan 1 - Dec 31).
     */
    public static function getSeasonLeaderboard(int $schoolId, ?int $year = null, bool $respectNextDayLock = true): array
    {
        self::ensureSchema();
        $db = Database::connect();
        $year = $year ?: (int)date('Y');
        $lockSql = $respectNextDayLock ? " AND (aa.course_id IS NULL OR DATE(sub.submitted_at) < CURDATE())" : "";

        $stmt = $db->prepare("
            SELECT sub.student_user_id,
                   COALESCE(NULLIF(st.full_name, ''), u.email) AS student_name,
                   st.school_name, st.current_class,
                   COUNT(DISTINCT sub.assessment_id) AS quizzes_count,
                   ROUND(SUM(COALESCE(sub.score_obtained, 0)), 1) AS total_points,
                   (SELECT sb.badge_key FROM student_season_badges sb WHERE sb.student_user_id = sub.student_user_id AND sb.equipped = 1 LIMIT 1) AS equipped_badge
            FROM assessment_submissions sub
            JOIN academic_assessments aa ON aa.id = sub.assessment_id
            LEFT JOIN aiverse_courses c ON c.id = aa.course_id
            JOIN users u ON u.id = sub.student_user_id
            LEFT JOIN students st ON st.user_id = u.id
            WHERE (aa.school_id = ? OR c.school_id = ?)
              AND sub.status IN ('submitted','evaluated','late')
              AND YEAR(sub.submitted_at) = ?{$lockSql}
            GROUP BY sub.student_user_id, student_name, st.school_name, st.current_class
            ORDER BY total_points DESC, quizzes_count DESC, sub.student_user_id ASC
        ");
        $stmt->execute([$schoolId, $schoolId, $year]);
        return $stmt->fetchAll();
    }

    public static function getStudentSeasonSummary(int $studentId, int $schoolId, bool $respectNextDayLock = true): array
    {
        $db = Database::connect();
        $curYear = (int)date('Y');
        $lastYear = $curYear - 1;
        $lockSql = $respectNextDayLock ? " AND (aa.course_id IS NULL OR DATE(sub.submitted_at) < CURDATE())" : "";

        $stmt = $db->prepare("
            SELECT YEAR(sub.submitted_at) AS yr,
                   ROUND(SUM(COALESCE(sub.score_obtained, 0)), 1) AS pts,
                   COUNT(DISTINCT sub.assessment_id) AS qcnt
            FROM assessment_submissions sub
            JOIN academic_assessments aa ON aa.id = sub.assessment_id
            LEFT JOIN aiverse_courses c ON c.id = aa.course_id
            WHERE sub.student_user_id = ?
              AND (aa.school_id = ? OR c.school_id = ?)
              AND sub.status IN ('submitted','evaluated','late')
              AND sub.submitted_at IS NOT NULL{$lockSql}
            GROUP BY YEAR(sub.submitted_at)
        ");
        $stmt->execute([$studentId, $schoolId, $schoolId]);
        $byYear = [];
        $totalQuizzes = 0;
        $allTimePoints = 0.0;
        foreach ($stmt->fetchAll() as $r) {
            $y = (int)$r['yr'];
            $p = (float)$r['pts'];
            $byYear[$y] = $p;
            $totalQuizzes += (int)$r['qcnt'];
            $allTimePoints += $p;
        }

        $bestPts = 0.0;
        $bestYear = null;
        foreach ($byYear as $y => $p) {
            if ($p >= $bestPts) {
                $bestPts = $p;
                $bestYear = $y;
            }
        }

        $allRanked = self::getSeasonLeaderboard($schoolId, $curYear, $respectNextDayLock);
        $myRank = null;
        foreach ($allRanked as $idx => $row) {
            if ((int)$row['student_user_id'] === $studentId) {
                $myRank = $idx + 1;
                break;
            }
        }

        return [
            'current_year'       => $curYear,
            'current_points'     => $byYear[$curYear] ?? 0.0,
            'last_season_points' => $byYear[$lastYear] ?? 0.0,
            'best_season_points' => $bestPts,
            'best_season_year'   => $bestYear,
            'all_time_points'    => $allTimePoints,
            'quizzes_played'     => $totalQuizzes,
            'current_rank'       => $myRank,
            'total_players'      => count($allRanked),
            'top3'               => array_slice($allRanked, 0, 3),
        ];
    }

    /**
     * Return student's unlocked badges, locked milestone badges, and currently equipped badge key.
     */
    public static function getStudentBadges(int $studentId, int $schoolId, bool $respectNextDayLock = true): array
    {
        self::syncPastSeasonRankBadges($schoolId);
        $summary = self::getStudentSeasonSummary($studentId, $schoolId, $respectNextDayLock);
        $db = Database::connect();

        $stmt = $db->prepare("SELECT badge_key, season_year, equipped, awarded_at FROM student_season_badges WHERE student_user_id = ? ORDER BY season_year DESC, id ASC");
        $stmt->execute([$studentId]);
        $dbBadges = $stmt->fetchAll();

        $unlocked = [];
        $equippedKey = null;
        foreach ($dbBadges as $b) {
            $k = (string)$b['badge_key'];
            $meta = self::badgeMeta($k, !empty($b['season_year']) ? (int)$b['season_year'] : null);
            $meta['unlocked'] = true;
            $meta['equipped'] = !empty($b['equipped']);
            $unlocked[$k] = $meta;
            if (!empty($b['equipped'])) {
                $equippedKey = $k;
            }
        }

        // Evaluate milestone badges dynamically from quizzes & all-time/best points
        $ptsForUnlock = max((float)$summary['current_points'], (float)$summary['best_season_points']);
        $qCount = (int)$summary['quizzes_played'];
        $locked = [];

        foreach (self::MILESTONES as $k => $m) {
            $isEarned = ($qCount >= $m['req_quizzes'] && $ptsForUnlock >= $m['req_points']);
            $meta = self::badgeMeta($k);
            $meta['unlocked'] = $isEarned;
            $meta['equipped'] = ($equippedKey === $k);
            if ($isEarned) {
                $unlocked[$k] = $meta;
            } else {
                $locked[$k] = $meta;
            }
        }

        foreach (self::getCustomBadges($schoolId) as $ck => $cm) {
            $isEarned = ($qCount >= (int)$cm['min_quizzes'] && $ptsForUnlock >= (int)$cm['min_points']);
            $meta = self::badgeMeta($ck);
            $meta['unlocked'] = $isEarned;
            $meta['equipped'] = ($equippedKey === $ck);
            if ($isEarned) {
                $unlocked[$ck] = $meta;
            } else {
                $locked[$ck] = $meta;
            }
        }

        // Default equipped badge if none selected yet
        if ($equippedKey === null && !empty($unlocked)) {
            $firstKey = (string)array_key_first($unlocked);
            $equippedKey = $firstKey;
            $unlocked[$firstKey]['equipped'] = true;
        }

        return [
            'unlocked' => array_values($unlocked),
            'locked'   => array_values($locked),
            'equipped' => $equippedKey,
            'summary'  => $summary,
        ];
    }

    public static function equipBadge(int $studentId, int $schoolId, string $badgeKey): bool
    {
        $info = self::getStudentBadges($studentId, $schoolId, false);
        $validKeys = array_column($info['unlocked'], 'key');
        if (!in_array($badgeKey, $validKeys, true)) {
            return false;
        }
        $db = Database::connect();
        $db->beginTransaction();
        try {
            $db->prepare("UPDATE student_season_badges SET equipped = 0 WHERE student_user_id = ?")->execute([$studentId]);
            $yr = null;
            if (preg_match('/^rank_[123]_(\d{4})$/', $badgeKey, $m)) {
                $yr = (int)$m[1];
            }
            $db->prepare("
                INSERT INTO student_season_badges (student_user_id, badge_key, season_year, equipped)
                VALUES (?, ?, ?, 1)
                ON DUPLICATE KEY UPDATE equipped = 1
            ")->execute([$studentId, $badgeKey, $yr]);
            $db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            return false;
        }
    }
}
