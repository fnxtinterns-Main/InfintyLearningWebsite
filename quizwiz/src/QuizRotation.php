<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * QuizWiz Daily Quiz (10-question shuffled deck), Active-Course Question Exclusion,
 * and Admin-Controlled Weekly Quiz Management.
 */
final class QuizRotation
{
    public const DAILY_QUESTION_COUNT = 10;

    private static bool $tablesReady = false;

    public static function ensureTables(PDO $db): void
    {
        if (self::$tablesReady) {
            return;
        }
        $sqlPath = dirname(__DIR__, 2) . '/shared/database/migrations/20261231_quiz_rotation_weekly.sql';
        if (is_file($sqlPath)) {
            $sql = (string)preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($sqlPath));
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
                if ($stmt !== '') {
                    $db->exec($stmt);
                }
            }
        }
        // Safe non-destructive status column on question_bank if not present
        try {
            $col = $db->query("SHOW COLUMNS FROM question_bank LIKE 'status'")->fetch();
            if (!$col) {
                $db->exec("ALTER TABLE question_bank ADD COLUMN status ENUM('published','draft','archived') NOT NULL DEFAULT 'published' AFTER difficulty");
            }
        } catch (\Throwable $e) {
            error_log('QuizRotation ensureTables question_bank.status check: ' . $e->getMessage());
        }
        self::$tablesReady = true;
    }

    /**
     * Cryptographically unpredictable Fisher-Yates shuffle.
     */
    public static function cryptoShuffle(array $items): array
    {
        $list = array_values($items);
        $n = count($list);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            if ($i !== $j) {
                [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
            }
        }
        return $list;
    }

    /**
     * Determine whether a course row is currently active on $today (YYYY-MM-DD).
     * Active = status is 'published' AND (active_until IS NULL OR active_until >= $today).
     */
    public static function isCourseActive(array $course, string $today): bool
    {
        if (($course['status'] ?? '') !== 'published') {
            return false;
        }
        $until = trim((string)($course['active_until'] ?? ''));
        if ($until !== '' && $until < $today) {
            return false;
        }
        return true;
    }

    /**
     * Build a live, uncached map of question_id -> ['active_courses' => [...], 'expired_courses' => [...]].
     * Inspects BOTH course_question_sets -> question_set_items AND academic_assessments.course_id.
     */
    public static function getCourseExclusionMap(PDO $db, ?string $today = null): array
    {
        self::ensureTables($db);
        $today = $today ?: date('Y-m-d');
        $map   = [];

        $addLink = static function (int $qid, array $course) use (&$map, $today): void {
            if ($qid <= 0) return;
            if (!isset($map[$qid])) {
                $map[$qid] = ['active_courses' => [], 'expired_courses' => []];
            }
            $entry = [
                'course_id'    => (int)$course['course_id'],
                'title'        => (string)$course['title'],
                'status'       => (string)$course['status'],
                'active_until' => $course['active_until'],
            ];
            $bucket = self::isCourseActive($course, $today) ? 'active_courses' : 'expired_courses';
            $map[$qid][$bucket][(int)$course['course_id']] = $entry;
        };

        // 1. Question sets assigned to courses
        $sql1 = "
            SELECT qsi.question_id, c.id AS course_id, c.title, c.status, c.active_until
            FROM course_question_sets cqs
            JOIN question_set_items qsi ON qsi.question_set_id = cqs.question_set_id
            JOIN question_sets qs ON qs.id = cqs.question_set_id AND qs.status = 'published'
            JOIN aiverse_courses c ON c.id = cqs.course_id
        ";
        foreach ($db->query($sql1)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $addLink((int)$r['question_id'], $r);
        }

        // 2. Legacy/direct academic_assessments linked to courses (questions_json may store question_bank IDs)
        $sql2 = "
            SELECT aa.questions_json, c.id AS course_id, c.title, c.status, c.active_until
            FROM academic_assessments aa
            JOIN aiverse_courses c ON c.id = aa.course_id
            WHERE aa.course_id IS NOT NULL AND aa.status != 'closed'
        ";
        foreach ($db->query($sql2)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $arr = json_decode((string)($r['questions_json'] ?? '[]'), true);
            if (!is_array($arr)) continue;
            foreach ($arr as $item) {
                $qid = is_numeric($item) ? (int)$item : (int)($item['question_id'] ?? $item['id'] ?? 0);
                if ($qid > 0) {
                    $addLink($qid, $r);
                }
            }
        }

        return $map;
    }

    /**
     * Fetch all published MCQ questions from question_bank that have valid options
     * and are NOT excluded by any active course.
     */
    public static function getEligibleDailyPool(PDO $db, ?string $today = null): array
    {
        self::ensureTables($db);
        $today = $today ?: date('Y-m-d');
        $exclMap = self::getCourseExclusionMap($db, $today);

        $rows = $db->query("
            SELECT q.id, q.question_text, q.question_type, q.options_json, q.correct_answer, q.explanation, q.difficulty, q.status
            FROM question_bank q
            WHERE q.question_type = 'mcq' AND q.status = 'published'
            ORDER BY q.id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $eligible = [];
        foreach ($rows as $row) {
            $qid  = (int)$row['id'];
            $opts = json_decode((string)($row['options_json'] ?? '[]'), true);
            if (!is_array($opts) || count($opts) < 2 || trim((string)$row['correct_answer']) === '') {
                continue;
            }
            if (!empty($exclMap[$qid]['active_courses'])) {
                continue;
            }
            $row['options'] = array_values($opts);
            $eligible[$qid] = $row;
        }
        return $eligible;
    }

    /**
     * Diagnostics and per-question eligibility visibility for the admin dashboard.
     */
    public static function getPoolDiagnostics(PDO $db, ?string $today = null): array
    {
        self::ensureTables($db);
        $today   = $today ?: date('Y-m-d');
        $exclMap = self::getCourseExclusionMap($db, $today);

        $all = $db->query("
            SELECT q.id, q.question_text, q.question_type, q.options_json, q.correct_answer, q.difficulty, q.status
            FROM question_bank q
            ORDER BY q.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $totalPublished = 0;
        $totalEligible  = 0;
        $excludedActive = 0;
        $expiredNowElig = 0;
        $questions      = [];

        foreach ($all as $r) {
            $qid  = (int)$r['id'];
            $opts = json_decode((string)($r['options_json'] ?? '[]'), true);
            $validMcq = ($r['question_type'] === 'mcq') && is_array($opts) && count($opts) >= 2 && trim((string)$r['correct_answer']) !== '';
            $isPub    = ($r['status'] === 'published');
            if ($isPub) {
                $totalPublished++;
            }

            $activeCourses  = array_values($exclMap[$qid]['active_courses'] ?? []);
            $expiredCourses = array_values($exclMap[$qid]['expired_courses'] ?? []);

            if (!$isPub || !$validMcq) {
                $eligState = 'unavailable';
                $reason    = !$isPub ? 'Status: ' . $r['status'] : 'Not a valid MCQ with >= 2 options and answer';
            } elseif (!empty($activeCourses)) {
                $eligState = 'excluded_active_course';
                $excludedActive++;
                $labels = array_map(fn($c) => $c['title'] . ($c['active_until'] ? ' (until ' . $c['active_until'] . ')' : ' (no expiry)'), $activeCourses);
                $reason = 'Excluded by active course(s): ' . implode(', ', $labels);
            } elseif (!empty($expiredCourses)) {
                $eligState = 'eligible_expired_course';
                $totalEligible++;
                $expiredNowElig++;
                $labels = array_map(fn($c) => $c['title'] . ($c['active_until'] ? ' (expired ' . $c['active_until'] . ')' : ''), $expiredCourses);
                $reason = 'Eligible (all courses expired: ' . implode(', ', $labels) . ')';
            } else {
                $eligState = 'eligible';
                $totalEligible++;
                $reason = 'Eligible for daily quiz';
            }

            $questions[] = [
                'id'               => $qid,
                'question_text'    => (string)$r['question_text'],
                'difficulty'       => (string)$r['difficulty'],
                'status'           => (string)$r['status'],
                'eligibility'      => $eligState,
                'reason'           => $reason,
                'active_courses'   => $activeCourses,
                'expired_courses'  => $expiredCourses,
            ];
        }

        return [
            'today'                      => $today,
            'total_published'            => $totalPublished,
            'total_eligible_daily'       => $totalEligible,
            'excluded_by_active_courses' => $excludedActive,
            'expired_course_now_eligible'=> $expiredNowElig,
            'sufficient_for_daily'       => $totalEligible >= self::DAILY_QUESTION_COUNT,
            'questions'                  => $questions,
        ];
    }

    /**
     * Persistent, concurrency-safe shuffled-deck draw of 10 distinct eligible questions
     * for a student's daily quiz on $periodKey (YYYY-MM-DD).
     */
    public static function drawDailyQuiz(PDO $db, int $studentUserId, string $periodKey, ?string $today = null): array
    {
        self::ensureTables($db);
        $today = $today ?: date('Y-m-d');

        $db->beginTransaction();
        try {
            // Serialize concurrent draws for the same student
            $lockUser = $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE");
            $lockUser->execute([$studentUserId]);

            // Check if a daily quiz snapshot already exists for this student & day
            $exStmt = $db->prepare("SELECT * FROM quizwiz_student_daily_quizzes WHERE student_user_id = ? AND period_key = ? LIMIT 1 FOR UPDATE");
            $exStmt->execute([$studentUserId, $periodKey]);
            $existing = $exStmt->fetch(PDO::FETCH_ASSOC);

            $eligible = self::getEligibleDailyPool($db, $today);

            if ($existing) {
                $qStmt = $db->prepare("
                    SELECT q.id, q.question_text, q.options_json, q.explanation, q.difficulty
                    FROM quizwiz_student_daily_quiz_questions dq
                    JOIN question_bank q ON q.id = dq.question_id
                    WHERE dq.daily_quiz_id = ?
                    ORDER BY dq.sort_order ASC
                ");
                $qStmt->execute([(int)$existing['id']]);
                $savedQs = $qStmt->fetchAll(PDO::FETCH_ASSOC);

                // Ensure no previously saved question became restricted by an active course while active
                $validSaved = [];
                foreach ($savedQs as $sq) {
                    if (isset($eligible[(int)$sq['id']])) {
                        $sq['options'] = $eligible[(int)$sq['id']]['options'];
                        $validSaved[] = $sq;
                    }
                }
                if (count($validSaved) === self::DAILY_QUESTION_COUNT) {
                    $db->commit();
                    return [
                        'sufficient'      => true,
                        'daily_quiz_id'   => (int)$existing['id'],
                        'status'          => (string)$existing['status'],
                        'cycle_number'    => (int)$existing['cycle_number'],
                        'available_count' => count($eligible),
                        'required_count'  => self::DAILY_QUESTION_COUNT,
                        'questions'       => $validSaved,
                    ];
                }
                // If an active quiz lost questions due to a course extension and is not completed, remove & redraw
                if ($existing['status'] !== 'completed') {
                    $db->prepare("DELETE FROM quizwiz_student_daily_quizzes WHERE id = ?")->execute([(int)$existing['id']]);
                } else {
                    $db->commit();
                    return [
                        'sufficient'      => count($validSaved) >= self::DAILY_QUESTION_COUNT,
                        'daily_quiz_id'   => (int)$existing['id'],
                        'status'          => 'completed',
                        'cycle_number'    => (int)$existing['cycle_number'],
                        'available_count' => count($eligible),
                        'required_count'  => self::DAILY_QUESTION_COUNT,
                        'questions'       => $validSaved,
                    ];
                }
            }

            if (count($eligible) < self::DAILY_QUESTION_COUNT) {
                self::logAudit($db, $studentUserId, 'daily_quiz_insufficient_pool', 'daily_quiz', null, [
                    'period_key' => $periodKey,
                    'available'  => count($eligible),
                    'required'   => self::DAILY_QUESTION_COUNT,
                ]);
                $db->commit();
                return [
                    'sufficient'      => false,
                    'daily_quiz_id'   => null,
                    'status'          => 'unavailable',
                    'cycle_number'    => 1,
                    'available_count' => count($eligible),
                    'required_count'  => self::DAILY_QUESTION_COUNT,
                    'questions'       => [],
                ];
            }

            // Determine current cycle and already-drawn question IDs in this cycle
            $cycStmt = $db->prepare("SELECT COALESCE(MAX(cycle_number), 1) FROM quizwiz_question_rotations WHERE student_user_id = ? AND quiz_mode = 'daily'");
            $cycStmt->execute([$studentUserId]);
            $cycle = max(1, (int)$cycStmt->fetchColumn());

            $drawnStmt = $db->prepare("SELECT question_id FROM quizwiz_question_rotations WHERE student_user_id = ? AND quiz_mode = 'daily' AND cycle_number = ?");
            $drawnStmt->execute([$studentUserId, $cycle]);
            $drawnIds = array_map('intval', $drawnStmt->fetchAll(PDO::FETCH_COLUMN));
            $drawnMap = array_flip($drawnIds);

            $unseenIds = [];
            foreach (array_keys($eligible) as $qid) {
                if (!isset($drawnMap[$qid])) {
                    $unseenIds[] = $qid;
                }
            }

            $selectedWithCycle = []; // [['qid' => int, 'cycle' => int]]
            $shuffledUnseen = self::cryptoShuffle($unseenIds);
            foreach ($shuffledUnseen as $qid) {
                if (count($selectedWithCycle) >= self::DAILY_QUESTION_COUNT) {
                    break;
                }
                $selectedWithCycle[] = ['qid' => $qid, 'cycle' => $cycle];
            }

            // Exhausted unseen pool: start a new cycle for remaining slots (never duplicating within this quiz)
            $displayCycle = $cycle;
            if (count($selectedWithCycle) < self::DAILY_QUESTION_COUNT) {
                $newCycle = $cycle + 1;
                $displayCycle = $newCycle;
                $alreadyInQuiz = array_flip(array_column($selectedWithCycle, 'qid'));
                $nextPool = [];
                foreach (array_keys($eligible) as $qid) {
                    if (!isset($alreadyInQuiz[$qid])) {
                        $nextPool[] = $qid;
                    }
                }
                $shuffledNext = self::cryptoShuffle($nextPool);
                foreach ($shuffledNext as $qid) {
                    if (count($selectedWithCycle) >= self::DAILY_QUESTION_COUNT) {
                        break;
                    }
                    $selectedWithCycle[] = ['qid' => $qid, 'cycle' => $newCycle];
                }
                self::logAudit($db, $studentUserId, 'daily_rotation_cycle_reset', 'rotation', null, [
                    'old_cycle' => $cycle,
                    'new_cycle' => $newCycle,
                    'pool_size' => count($eligible),
                ]);
            }

            // Persist quiz snapshot & rotation draws
            $insQuiz = $db->prepare("
                INSERT INTO quizwiz_student_daily_quizzes (student_user_id, period_key, cycle_number, question_count, status)
                VALUES (?, ?, ?, ?, 'active')
            ");
            $insQuiz->execute([$studentUserId, $periodKey, $displayCycle, self::DAILY_QUESTION_COUNT]);
            $dailyQuizId = (int)$db->lastInsertId();

            $insQQ = $db->prepare("INSERT INTO quizwiz_student_daily_quiz_questions (daily_quiz_id, question_id, sort_order) VALUES (?, ?, ?)");
            $insRot = $db->prepare("INSERT INTO quizwiz_question_rotations (student_user_id, quiz_mode, cycle_number, question_id, daily_quiz_id) VALUES (?, 'daily', ?, ?, ?)");

            $outQuestions = [];
            foreach ($selectedWithCycle as $idx => $item) {
                $qid = $item['qid'];
                $insQQ->execute([$dailyQuizId, $qid, $idx + 1]);
                $insRot->execute([$studentUserId, $item['cycle'], $qid, $dailyQuizId]);
                $q = $eligible[$qid];
                $outQuestions[] = [
                    'id'            => $qid,
                    'question_text' => (string)$q['question_text'],
                    'options'       => $q['options'],
                    'difficulty'    => (string)$q['difficulty'],
                ];
            }

            $db->commit();
            return [
                'sufficient'      => true,
                'daily_quiz_id'   => $dailyQuizId,
                'status'          => 'active',
                'cycle_number'    => $displayCycle,
                'available_count' => count($eligible),
                'required_count'  => self::DAILY_QUESTION_COUNT,
                'questions'       => $outQuestions,
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Grade a student's daily quiz purely on the server using persisted quiz questions.
     * Never trusts question IDs or correctness flags from the client.
     */
    public static function gradeDailyQuiz(PDO $db, int $studentUserId, int $dailyQuizId, string $periodKey, array $answersByQid): array
    {
        self::ensureTables($db);
        $qQuiz = $db->prepare("SELECT * FROM quizwiz_student_daily_quizzes WHERE id = ? AND student_user_id = ? AND period_key = ? LIMIT 1");
        $qQuiz->execute([$dailyQuizId, $studentUserId, $periodKey]);
        $quiz = $qQuiz->fetch(PDO::FETCH_ASSOC);
        if (!$quiz) {
            throw new InvalidArgumentException('Daily quiz session not found.');
        }

        $qStmt = $db->prepare("
            SELECT q.id, q.correct_answer, q.explanation
            FROM quizwiz_student_daily_quiz_questions dq
            JOIN question_bank q ON q.id = dq.question_id
            WHERE dq.daily_quiz_id = ?
            ORDER BY dq.sort_order ASC
        ");
        $qStmt->execute([$dailyQuizId]);
        $questions = $qStmt->fetchAll(PDO::FETCH_ASSOC);

        [$correct, $wrong, $unanswered, $breakdown] = self::evaluateAnswers($questions, $answersByQid);

        $db->prepare("UPDATE quizwiz_student_daily_quizzes SET status = 'completed', completed_at = COALESCE(completed_at, NOW()) WHERE id = ?")
           ->execute([$dailyQuizId]);

        $scoreRes = AiqcVerification::recordChampionshipAttempt($db, $studentUserId, 'daily', $periodKey, $correct, $wrong, $unanswered);
        return $scoreRes + [
            'correct'    => $correct,
            'wrong'      => $wrong,
            'unanswered' => $unanswered,
            'breakdown'  => $breakdown,
        ];
    }

    /**
     * Create or update a weekly quiz draft (1 quiz per week_key).
     */
    public static function saveWeeklyDraft(PDO $db, int $adminId, array $data, array $questionIds): array
    {
        self::ensureTables($db);
        $id          = (int)($data['id'] ?? 0);
        $weekKey     = trim((string)($data['week_key'] ?? ''));
        $title       = trim((string)($data['title'] ?? ''));
        $desc        = trim((string)($data['description'] ?? ''));
        $reqCount    = max(1, min(100, (int)($data['required_question_count'] ?? 10)));
        $availFrom   = trim((string)($data['available_from'] ?? '')) ?: null;
        $availUntil  = trim((string)($data['available_until'] ?? '')) ?: null;
        $distinctIds = array_values(array_unique(array_filter(array_map('intval', $questionIds), fn($x) => $x > 0)));

        if (!preg_match('/^\d{4}-W\d{2}$/', $weekKey)) {
            throw new InvalidArgumentException('Competition week must be in YYYY-Www format (e.g. 2026-W53).');
        }
        if ($title === '') {
            throw new InvalidArgumentException('Weekly quiz title is required.');
        }

        $db->beginTransaction();
        try {
            if ($id > 0) {
                $cur = $db->prepare("SELECT * FROM quizwiz_weekly_quizzes WHERE id = ? FOR UPDATE");
                $cur->execute([$id]);
                $existing = $cur->fetch(PDO::FETCH_ASSOC);
                if (!$existing) {
                    throw new InvalidArgumentException('Weekly quiz not found.');
                }
                if ($existing['status'] === 'published' && (int)$existing['attempt_started_count'] > 0) {
                    throw new InvalidArgumentException('Cannot silently edit a published weekly quiz after student attempts have started. Use the controlled correction workflow.');
                }
                $db->prepare("
                    UPDATE quizwiz_weekly_quizzes
                    SET week_key = ?, title = ?, description = ?, required_question_count = ?,
                        available_from = ?, available_until = ?
                    WHERE id = ?
                ")->execute([$weekKey, $title, $desc, $reqCount, $availFrom, $availUntil, $id]);
                $quizId = $id;
            } else {
                $dup = $db->prepare("SELECT id FROM quizwiz_weekly_quizzes WHERE week_key = ? LIMIT 1");
                $dup->execute([$weekKey]);
                if ($dup->fetchColumn()) {
                    throw new InvalidArgumentException("An official weekly quiz already exists for week {$weekKey}.");
                }
                $db->prepare("
                    INSERT INTO quizwiz_weekly_quizzes
                        (week_key, title, description, required_question_count, status, available_from, available_until, created_by)
                    VALUES (?, ?, ?, ?, 'draft', ?, ?, ?)
                ")->execute([$weekKey, $title, $desc, $reqCount, $availFrom, $availUntil, $adminId]);
                $quizId = (int)$db->lastInsertId();
            }

            $db->prepare("DELETE FROM quizwiz_weekly_quiz_questions WHERE weekly_quiz_id = ?")->execute([$quizId]);
            $insQ = $db->prepare("INSERT INTO quizwiz_weekly_quiz_questions (weekly_quiz_id, question_id, sort_order) VALUES (?, ?, ?)");
            foreach ($distinctIds as $idx => $qid) {
                $insQ->execute([$quizId, $qid, $idx + 1]);
            }

            self::logAudit($db, $adminId, $id > 0 ? 'weekly_quiz_updated' : 'weekly_quiz_created', 'weekly_quiz', $quizId, [
                'week_key'       => $weekKey,
                'question_count' => count($distinctIds),
            ]);

            $db->commit();
            return self::getWeeklyQuizById($db, $quizId) ?? [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function publishWeeklyQuiz(PDO $db, int $weeklyQuizId, int $adminId, ?string $today = null): array
    {
        self::ensureTables($db);
        $today = $today ?: date('Y-m-d');
        $eligible = self::getEligibleDailyPool($db, $today);

        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT * FROM quizwiz_weekly_quizzes WHERE id = ? FOR UPDATE");
            $stmt->execute([$weeklyQuizId]);
            $quiz = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$quiz) {
                throw new InvalidArgumentException('Weekly quiz not found.');
            }

            $qStmt = $db->prepare("SELECT question_id FROM quizwiz_weekly_quiz_questions WHERE weekly_quiz_id = ? ORDER BY sort_order ASC");
            $qStmt->execute([$weeklyQuizId]);
            $qids = array_map('intval', $qStmt->fetchAll(PDO::FETCH_COLUMN));

            $req = (int)$quiz['required_question_count'];
            if (count($qids) !== $req) {
                throw new InvalidArgumentException("Weekly quiz requires exactly {$req} distinct questions before publishing (currently " . count($qids) . ").");
            }
            foreach ($qids as $qid) {
                if (!isset($eligible[$qid])) {
                    throw new InvalidArgumentException("Question #{$qid} is ineligible or excluded by an active course and cannot be published.");
                }
            }

            $db->prepare("UPDATE quizwiz_weekly_quizzes SET status = 'published', published_by = ?, published_at = NOW() WHERE id = ?")
               ->execute([$adminId, $weeklyQuizId]);

            self::logAudit($db, $adminId, 'weekly_quiz_published', 'weekly_quiz', $weeklyQuizId, ['week_key' => $quiz['week_key']]);
            $db->commit();
            return self::getWeeklyQuizById($db, $weeklyQuizId) ?? [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function unpublishWeeklyQuiz(PDO $db, int $weeklyQuizId, int $adminId): array
    {
        self::ensureTables($db);
        $db->prepare("UPDATE quizwiz_weekly_quizzes SET status = 'draft' WHERE id = ?")->execute([$weeklyQuizId]);
        self::logAudit($db, $adminId, 'weekly_quiz_unpublished', 'weekly_quiz', $weeklyQuizId, []);
        return self::getWeeklyQuizById($db, $weeklyQuizId) ?? [];
    }

    public static function correctPublishedWeeklyQuiz(PDO $db, int $weeklyQuizId, int $adminId, array $newQuestionIds, string $reason, ?string $today = null): array
    {
        self::ensureTables($db);
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A correction audit reason is required to modify a published weekly quiz.');
        }
        $today = $today ?: date('Y-m-d');
        $eligible = self::getEligibleDailyPool($db, $today);
        $distinctIds = array_values(array_unique(array_filter(array_map('intval', $newQuestionIds), fn($x) => $x > 0)));

        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT * FROM quizwiz_weekly_quizzes WHERE id = ? FOR UPDATE");
            $stmt->execute([$weeklyQuizId]);
            $quiz = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$quiz) {
                throw new InvalidArgumentException('Weekly quiz not found.');
            }
            $req = (int)$quiz['required_question_count'];
            if (count($distinctIds) !== $req) {
                throw new InvalidArgumentException("Controlled correction requires exactly {$req} distinct eligible questions.");
            }
            foreach ($distinctIds as $qid) {
                if (!isset($eligible[$qid])) {
                    throw new InvalidArgumentException("Question #{$qid} is ineligible or excluded by an active course.");
                }
            }

            $oldStmt = $db->prepare("SELECT question_id FROM quizwiz_weekly_quiz_questions WHERE weekly_quiz_id = ? ORDER BY sort_order ASC");
            $oldStmt->execute([$weeklyQuizId]);
            $oldIds = array_map('intval', $oldStmt->fetchAll(PDO::FETCH_COLUMN));

            $db->prepare("DELETE FROM quizwiz_weekly_quiz_questions WHERE weekly_quiz_id = ?")->execute([$weeklyQuizId]);
            $ins = $db->prepare("INSERT INTO quizwiz_weekly_quiz_questions (weekly_quiz_id, question_id, sort_order) VALUES (?, ?, ?)");
            foreach ($distinctIds as $idx => $qid) {
                $ins->execute([$weeklyQuizId, $qid, $idx + 1]);
            }

            $db->prepare("INSERT INTO quizwiz_weekly_corrections (weekly_quiz_id, admin_user_id, reason, previous_question_ids_json, new_question_ids_json) VALUES (?, ?, ?, ?, ?)")
               ->execute([$weeklyQuizId, $adminId, $reason, json_encode($oldIds), json_encode($distinctIds)]);
            self::logAudit($db, $adminId, 'weekly_quiz_corrected', 'weekly_quiz', $weeklyQuizId, ['reason' => $reason]);

            $db->commit();
            return self::getWeeklyQuizById($db, $weeklyQuizId) ?? [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function getWeeklyQuizById(PDO $db, int $weeklyQuizId): ?array
    {
        self::ensureTables($db);
        $stmt = $db->prepare("SELECT * FROM quizwiz_weekly_quizzes WHERE id = ? LIMIT 1");
        $stmt->execute([$weeklyQuizId]);
        $quiz = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$quiz) return null;

        $qStmt = $db->prepare("
            SELECT q.id, q.question_text, q.options_json, q.correct_answer, q.explanation, q.difficulty, q.status
            FROM quizwiz_weekly_quiz_questions wqq
            JOIN question_bank q ON q.id = wqq.question_id
            WHERE wqq.weekly_quiz_id = ?
            ORDER BY wqq.sort_order ASC
        ");
        $qStmt->execute([$weeklyQuizId]);
        $qs = $qStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($qs as &$q) {
            $q['options'] = json_decode((string)($q['options_json'] ?? '[]'), true) ?: [];
        }
        $quiz['questions'] = $qs;
        return $quiz;
    }

    public static function listWeeklyQuizzes(PDO $db): array
    {
        self::ensureTables($db);
        return $db->query("
            SELECT w.*, (SELECT COUNT(*) FROM quizwiz_weekly_quiz_questions q WHERE q.weekly_quiz_id = w.id) AS selected_count
            FROM quizwiz_weekly_quizzes w
            ORDER BY w.week_key DESC, w.id DESC
            LIMIT 50
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getPublishedWeeklyQuiz(PDO $db, string $weekKey, ?string $now = null): ?array
    {
        self::ensureTables($db);
        $now = $now ?: date('Y-m-d H:i:s');
        $stmt = $db->prepare("
            SELECT * FROM quizwiz_weekly_quizzes
            WHERE week_key = ? AND status = 'published'
              AND (available_from IS NULL OR available_from <= ?)
              AND (available_until IS NULL OR available_until >= ?)
            LIMIT 1
        ");
        $stmt->execute([$weekKey, $now, $now]);
        $quiz = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$quiz) return null;
        return self::getWeeklyQuizById($db, (int)$quiz['id']);
    }

    public static function gradeWeeklyQuiz(PDO $db, int $studentUserId, int $weeklyQuizId, string $weekKey, array $answersByQid): array
    {
        self::ensureTables($db);
        $quiz = self::getPublishedWeeklyQuiz($db, $weekKey);
        if (!$quiz || (int)$quiz['id'] !== $weeklyQuizId) {
            throw new InvalidArgumentException('Published weekly quiz is not available for this week.');
        }

        $db->prepare("UPDATE quizwiz_weekly_quizzes SET attempt_started_count = attempt_started_count + 1 WHERE id = ?")
           ->execute([$weeklyQuizId]);

        [$correct, $wrong, $unanswered, $breakdown] = self::evaluateAnswers($quiz['questions'], $answersByQid);
        $scoreRes = AiqcVerification::recordChampionshipAttempt($db, $studentUserId, 'weekly', $weekKey, $correct, $wrong, $unanswered);

        return $scoreRes + [
            'correct'    => $correct,
            'wrong'      => $wrong,
            'unanswered' => $unanswered,
            'breakdown'  => $breakdown,
        ];
    }

    private static function evaluateAnswers(array $questions, array $answersByQid): array
    {
        $correct = 0;
        $wrong = 0;
        $unanswered = 0;
        $breakdown = [];
        foreach ($questions as $q) {
            $qid = (int)$q['id'];
            $sub = trim((string)($answersByQid[$qid] ?? $answersByQid[(string)$qid] ?? ''));
            $ans = trim((string)($q['correct_answer'] ?? ''));
            if ($sub === '') {
                $unanswered++;
                $state = 'unanswered';
            } elseif (strtolower($sub) === strtolower($ans)) {
                $correct++;
                $state = 'correct';
            } else {
                $wrong++;
                $state = 'wrong';
            }
            $breakdown[$qid] = [
                'state'          => $state,
                'correct_answer' => $ans,
                'explanation'    => (string)($q['explanation'] ?? ''),
            ];
        }
        return [$correct, $wrong, $unanswered, $breakdown];
    }

    public static function logAudit(PDO $db, ?int $userId, string $action, string $entityType, ?int $entityId, array $meta): void
    {
        try {
            $db->prepare("INSERT INTO audit_logs (user_id, action, entity_type, entity_id, metadata, ip_address) VALUES (?, ?, ?, ?, ?, ?)")
               ->execute([$userId, $action, $entityType, $entityId, json_encode($meta, JSON_UNESCAPED_UNICODE), (string)($_SERVER['REMOTE_ADDR'] ?? '')]);
        } catch (\Throwable $e) {
            error_log('QuizRotation::logAudit failed: ' . $e->getMessage());
        }
    }
}
