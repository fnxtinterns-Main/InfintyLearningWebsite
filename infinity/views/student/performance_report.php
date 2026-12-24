<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\Helper;
use App\AcademicAssessment;

Auth::requireLogin();
$user = Auth::user();
$role = $user['role'] ?? '';
$db = Database::connect();
AcademicAssessment::ensureTable();

$isStaff = false;
$schoolId = (int)($user['school_id'] ?? 0);
$studentId = 0;

if ($role === 'student') {
    $studentId = (int)$user['id'];
} elseif (Auth::isSuperAdmin()) {
    $isStaff = true;
    $studentId = (int)($_GET['student_id'] ?? 0);
    if (!empty($_GET['school_id'])) {
        $schoolId = (int)$_GET['school_id'];
    }
} elseif (in_array($role, ['school_admin', 'admin', 'teacher'], true) && ($user['status'] ?? '') === 'active' && $schoolId > 0) {
    $isStaff = true;
    $reqId = (int)($_GET['student_id'] ?? 0);
    if ($reqId > 0) {
        $chk = $db->prepare("SELECT 1 FROM users WHERE id = ? AND role = 'student' AND school_id = ? LIMIT 1");
        $chk->execute([$reqId, $schoolId]);
        $studentId = $chk->fetch() ? $reqId : 0;
    }
} elseif ($role === 'parent') {
    $reqId = (int)($_GET['student_id'] ?? 0);
    $chk = $db->prepare("SELECT 1 FROM student_parents sp JOIN parents p ON p.id = sp.parent_id WHERE p.user_id = ? AND sp.student_user_id = ? LIMIT 1");
    $chk->execute([(int)$user['id'], $reqId]);
    $studentId = $chk->fetch() ? $reqId : 0;
} else {
    Helper::redirect('/dashboard');
}

// For staff: load student selector list (students in same school, or all if superadmin with no school)
$staffStudents = [];
if ($isStaff) {
    if ($schoolId > 0) {
        $stListStmt = $db->prepare("
            SELECT u.id, COALESCE(NULLIF(s.full_name, ''), u.email) AS name, u.email
            FROM users u
            LEFT JOIN students s ON s.user_id = u.id
            WHERE u.role = 'student' AND u.school_id = ?
            ORDER BY name ASC
            LIMIT 500
        ");
        $stListStmt->execute([$schoolId]);
    } else {
        $stListStmt = $db->query("
            SELECT u.id, COALESCE(NULLIF(s.full_name, ''), u.email) AS name, u.email
            FROM users u
            LEFT JOIN students s ON s.user_id = u.id
            WHERE u.role = 'student'
            ORDER BY name ASC
            LIMIT 500
        ");
    }
    $staffStudents = $stListStmt->fetchAll();
    if ($studentId === 0 && !empty($staffStudents)) {
        $studentId = (int)$staffStudents[0]['id'];
    }
}

if (!$studentId) {
    if ($isStaff) {
        $pageTitle = 'Student Performance Report';
        require \App\Helper::view('layouts/header.php');
        echo '<section class="section-sm"><div class="container"><div class="card" style="padding:32px; text-align:center;"><h2>No Students Found</h2><p class="muted">No student records are available to display.</p><a href="/school/results" class="btn btn-primary">← Back to Results</a></div></div></section>';
        require \App\Helper::view('layouts/footer.php');
        exit;
    }
    Helper::redirect('/dashboard');
}

// Fetch student info
$stuStmt = $db->prepare("
    SELECT u.id, u.email, u.school_id, s.full_name, s.current_class AS class_level, s.school_name AS student_school_name,
           s.registration_number AS reg_number, s.roll_number, sc.name AS school_name
    FROM users u
    LEFT JOIN students s ON s.user_id = u.id
    LEFT JOIN schools sc ON sc.id = u.school_id
    WHERE u.id = ? LIMIT 1
");
$stuStmt->execute([$studentId]);
$studentInfo = $stuStmt->fetch();
if (!$studentInfo) {
    Helper::redirect($isStaff ? '/school/results' : '/dashboard');
}

$stuSchoolId = (int)($studentInfo['school_id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'equip_badge' && $role === 'student') {
    if (\App\Session::verifyCsrf($_POST['csrf'] ?? null)) {
        \App\SeasonBadges::equipBadge($studentId, $stuSchoolId, trim((string)($_POST['badge_key'] ?? '')));
    }
    Helper::redirect('/student/performance');
}
$seasonBadgeInfo = \App\SeasonBadges::getStudentBadges($studentId, $stuSchoolId, !$isStaff);
$seasonSummary   = $seasonBadgeInfo['summary'];
$equippedBadge   = $seasonBadgeInfo['equipped'];

$rankedCerts = [];
if ($isStaff) {
    try {
        $rcStmt = $db->prepare("SELECT id, title, certificate_type, metadata FROM certificates WHERE student_user_id = ? ORDER BY issued_at DESC");
        $rcStmt->execute([$studentId]);
        $rankedCerts = array_values(array_filter($rcStmt->fetchAll(), static function ($rc) {
            if (($rc['certificate_type'] ?? 'participant') !== 'participant') return true;
            $m = json_decode((string)($rc['metadata'] ?? '{}'), true) ?: [];
            return !empty($m['rank']) && $m['rank'] !== 'Participant';
        }));
    } catch (\Throwable $e) {}
}

$studentName = trim((string)($studentInfo['full_name'] ?? '')) ?: (string)$studentInfo['email'];
$filterAssessmentId = (int)($_GET['assessment_id'] ?? 0);

// Fetch all completed submissions chronologically
$subStmt = $db->prepare("
    SELECT sub.id AS submission_id, sub.assessment_id, sub.answers_json, sub.score_obtained,
           sub.is_evaluated, sub.teacher_feedback, sub.status, sub.submitted_at,
           aa.title, aa.total_marks, aa.passing_marks, aa.course_id, aa.folder_name, aa.questions_json,
           ac.title AS course_title, s.name AS subject_name
    FROM assessment_submissions sub
    JOIN academic_assessments aa ON aa.id = sub.assessment_id
    LEFT JOIN aiverse_courses ac ON ac.id = aa.course_id
    LEFT JOIN subjects s ON s.id = aa.subject_id
    WHERE sub.student_user_id = ? AND sub.status IN ('submitted', 'evaluated', 'late')
    ORDER BY sub.submitted_at ASC, sub.id ASC
");
$subStmt->execute([$studentId]);
$rawSubmissions = $subStmt->fetchAll();

$quizzes = [];
$chartLabels = [];
$chartPcts = [];
$chartMeta = [];
$unlockedPcts = [];
$totalCorrect = 0;
$totalAutoQuestions = 0;
$csvRows = [];

foreach ($rawSubmissions as $row) {
    $isCourseQuiz = !empty($row['course_id']);
    $sameDay = !empty($row['submitted_at']) && date('Y-m-d', strtotime((string)$row['submitted_at'])) >= date('Y-m-d');
    $lockedForStudent = (!$isStaff && $isCourseQuiz && $sameDay);

    $questions = json_decode((string)($row['questions_json'] ?? ''), true);
    if (!is_array($questions)) $questions = [];

    $decodedAns = json_decode((string)($row['answers_json'] ?? ''), true);
    if (!is_array($decodedAns)) $decodedAns = [];
    $studentAnswers = (isset($decodedAns['answers']) && is_array($decodedAns['answers'])) ? $decodedAns['answers'] : $decodedAns;

    $totalMarks = max(0.0, (float)($row['total_marks'] ?? 0));
    $scoreObtained = $row['score_obtained'] !== null ? (float)$row['score_obtained'] : null;
    $pct = (!$lockedForStudent && $scoreObtained !== null && $totalMarks > 0)
        ? round(($scoreObtained / $totalMarks) * 100, 1)
        : null;

    $qCorrect = 0;
    $qWrong = 0;
    $qSkipped = 0;
    $questionRows = [];

    if (!$lockedForStudent) {
        foreach ($questions as $idx => $q) {
            $qId = (string)($q['id'] ?? $idx);
            $qType = (string)($q['question_type'] ?? 'mcq');
            $marks = (float)($q['marks'] ?? 1.0);
            $negMarks = (float)($q['negative_marks'] ?? 0.0);
            $stuAns = trim((string)($studentAnswers[$qId] ?? ''));
            $corrAns = trim((string)($q['correct_answer'] ?? ''));

            if ($qType === 'mcq' || $qType === 'true_false') {
                $totalAutoQuestions++;
                if ($stuAns === '') {
                    $status = 'skipped';
                    $qSkipped++;
                    $earned = 0.0;
                } elseif ($corrAns !== '' && strcasecmp($stuAns, $corrAns) === 0) {
                    $status = 'correct';
                    $qCorrect++;
                    $totalCorrect++;
                    $earned = $marks;
                } else {
                    $status = 'wrong';
                    $qWrong++;
                    $earned = $negMarks > 0 ? -$negMarks : 0.0;
                }
            } else {
                $status = $stuAns === '' ? 'skipped' : 'manual';
                if ($stuAns === '') $qSkipped++;
                $earned = null;
            }

            $questionRows[] = [
                'num'            => $idx + 1,
                'question_text'  => (string)($q['question_text'] ?? ''),
                'question_type'  => $qType,
                'student_answer' => $stuAns,
                'correct_answer' => $corrAns,
                'explanation'    => (string)($q['explanation'] ?? ''),
                'status'         => $status,
                'marks'          => $marks,
                'earned'         => $earned,
            ];

            $csvRows[] = [
                (string)$row['title'],
                (string)($row['course_title'] ?: ($row['subject_name'] ?: 'General')),
                $row['submitted_at'] ? date('Y-m-d H:i', strtotime((string)$row['submitted_at'])) : '',
                $scoreObtained !== null ? (string)$scoreObtained : 'Pending',
                (string)$totalMarks,
                $pct !== null ? $pct . '%' : 'Pending',
                (string)($idx + 1),
                (string)($q['question_text'] ?? ''),
                $stuAns !== '' ? $stuAns : 'Not Answered',
                $corrAns,
                ucfirst($status),
                $earned !== null ? (string)$earned : 'Manual',
            ];
        }

        if ($pct !== null) {
            $unlockedPcts[] = $pct;
            $chartLabels[] = mb_strimwidth((string)$row['title'], 0, 20, '…') . ' (' . date('d M', strtotime((string)$row['submitted_at'])) . ')';
            $chartPcts[] = $pct;
            $chartMeta[] = [
                'title' => (string)$row['title'],
                'score' => $scoreObtained,
                'total' => $totalMarks,
                'date'  => date('d M Y, h:i A', strtotime((string)$row['submitted_at'])),
            ];
        }
    }

    $quizzes[] = [
        'assessment_id'    => (int)$row['assessment_id'],
        'course_id'        => (int)($row['course_id'] ?? 0),
        'title'            => (string)$row['title'],
        'course_title'     => (string)($row['course_title'] ?: ''),
        'folder_name'      => (string)($row['folder_name'] ?: ''),
        'subject_name'     => (string)($row['subject_name'] ?: 'General'),
        'submitted_at'     => (string)($row['submitted_at'] ?? ''),
        'total_marks'      => $totalMarks,
        'score_obtained'   => $scoreObtained,
        'pct'              => $pct,
        'is_evaluated'     => !empty($row['is_evaluated']),
        'teacher_feedback' => (string)($row['teacher_feedback'] ?? ''),
        'locked'           => $lockedForStudent,
        'correct_count'    => $qCorrect,
        'wrong_count'      => $qWrong,
        'skipped_count'    => $qSkipped,
        'questions'        => $questionRows,
    ];
}

// KPI Calculations
$quizzesCount = count($quizzes);
$avgPct = !empty($unlockedPcts) ? round(array_sum($unlockedPcts) / count($unlockedPcts), 1) : 0.0;
$bestPct = !empty($unlockedPcts) ? max($unlockedPcts) : 0.0;
$accuracyPct = $totalAutoQuestions > 0 ? round(($totalCorrect / $totalAutoQuestions) * 100, 1) : 0.0;
$trendDelta = count($unlockedPcts) >= 2 ? round($unlockedPcts[count($unlockedPcts) - 1] - $unlockedPcts[0], 1) : null;

$displayQuizzes = array_reverse($quizzes); // Newest first for reading
if ($filterAssessmentId > 0) {
    $displayQuizzes = array_values(array_filter($displayQuizzes, static fn($q) => $q['assessment_id'] === $filterAssessmentId));
}

// Compute student's private rank per unlocked course
$courseRankMap = [];
$courseIdsForRank = array_values(array_unique(array_filter(array_map(static fn($q) => !$q['locked'] ? (int)$q['course_id'] : 0, $displayQuizzes))));
if (!empty($courseIdsForRank)) {
    $rkSql = $isStaff
        ? "SELECT sub.student_user_id, ROUND(SUM(COALESCE(sub.score_obtained, 0)), 1) AS total_score, COUNT(DISTINCT sub.assessment_id) AS attempts
           FROM assessment_submissions sub JOIN academic_assessments aa ON aa.id = sub.assessment_id
           WHERE aa.course_id = ? AND sub.status IN ('submitted','evaluated','late')
           GROUP BY sub.student_user_id ORDER BY total_score DESC, attempts DESC"
        : "SELECT sub.student_user_id, ROUND(SUM(COALESCE(sub.score_obtained, 0)), 1) AS total_score, COUNT(DISTINCT sub.assessment_id) AS attempts
           FROM assessment_submissions sub JOIN academic_assessments aa ON aa.id = sub.assessment_id
           WHERE aa.course_id = ? AND sub.status IN ('submitted','evaluated','late') AND DATE(sub.submitted_at) < CURDATE()
           GROUP BY sub.student_user_id ORDER BY total_score DESC, attempts DESC";
    $rkStmt = $db->prepare($rkSql);
    foreach ($courseIdsForRank as $rcid) {
        $rkStmt->execute([$rcid]);
        $rkRows = $rkStmt->fetchAll();
        foreach ($rkRows as $idx => $rr) {
            if ((int)$rr['student_user_id'] === $studentId) {
                $courseRankMap[$rcid] = ['rank' => $idx + 1, 'total' => count($rkRows)];
                break;
            }
        }
    }
}

$backUrl = $isStaff ? '/school/results' : '/dashboard';
$pageTitle = 'Performance Report — ' . $studentName;
require \App\Helper::view('layouts/header.php');
?>
<style>
@media print {
    .no-print, .navbar, .footer, .breadcrumb-bar, #ilCookieBanner { display: none !important; }
    body { background: #fff !important; color: #000 !important; }
    .container { max-width: 100% !important; width: 100% !important; padding: 0 !important; margin: 0 !important; }
    .card { box-shadow: none !important; border: 1px solid #CBD5E1 !important; break-inside: avoid; }
    .perf-quiz-card { break-inside: auto; }
    .perf-q-row { break-inside: avoid; }
    details.perf-details > *:not(summary) { display: block !important; }
}
</style>

<section class="section-sm">
    <div class="container">
        <!-- HEADER & ACTIONS -->
        <div class="dashboard-header" style="flex-wrap:wrap; gap:14px; align-items:center; margin-bottom:20px;">
            <div>
                <span class="kicker">📊 PERFORMANCE REPORT</span>
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                    <h1 style="margin:2px 0 0; font-size:26px;"><?= Helper::e($studentName) ?></h1>
                    <?php if (!empty($equippedBadge)): ?>
                        <span title="<?= Helper::e(\App\SeasonBadges::badgeMeta($equippedBadge)['title']) ?>"><?= \App\SeasonBadges::renderBadgeSvg($equippedBadge, null, 38) ?></span>
                    <?php endif; ?>
                </div>
                <p class="muted" style="margin:4px 0 0; font-size:13.5px;">
                    <?= Helper::e($studentInfo['email']) ?>
                    <?php if (!empty($studentInfo['class_level'])): ?> • Class: <strong><?= Helper::e($studentInfo['class_level']) ?></strong><?php endif; ?>
                    <?php if (!empty($studentInfo['student_school_name'])): ?> • School: <strong><?= Helper::e($studentInfo['student_school_name']) ?></strong><?php endif; ?>
                </p>
            </div>
            <div class="no-print" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                <a href="<?= Helper::e($backUrl) ?>" class="btn btn-sm btn-outline-secondary">← Back</a>
                <?php foreach ($rankedCerts as $rc): ?>
                    <?php $rcMeta = json_decode((string)($rc['metadata'] ?? '{}'), true) ?: []; ?>
                    <a href="/cert-download.php?id=<?= (int)$rc['id'] ?>" class="btn btn-sm btn-outline-primary" title="<?= Helper::e((string)$rc['title']) ?>">
                        🏆 <?= Helper::e((string)($rcMeta['rank'] ?? 'Rank Certificate')) ?>
                    </a>
                <?php endforeach; ?>
                <?php if (!empty($csvRows)): ?>
                    <button type="button" onclick="downloadPerformanceCSV()" class="btn btn-sm btn-outline-primary">📥 Download CSV</button>
                <?php endif; ?>
                <button type="button" onclick="window.print()" class="btn btn-sm btn-primary">🖨️ Download PDF / Print</button>
            </div>
        </div>

        <?php if ($isStaff && !empty($staffStudents)): ?>
            <form method="get" action="" class="card no-print" style="padding:14px 18px; margin-bottom:18px; display:flex; gap:12px; align-items:center; flex-wrap:wrap;">
                <label for="studentSelect" style="font-weight:700; font-size:13px; margin:0;">👩‍🎓 Select Student:</label>
                <select id="studentSelect" name="student_id" class="form-control" style="max-width:340px; width:100%;" onchange="this.form.submit()">
                    <?php foreach ($staffStudents as $st): ?>
                        <option value="<?= (int)$st['id'] ?>"<?= (int)$st['id'] === $studentId ? ' selected' : '' ?>>
                            <?= Helper::e($st['name']) ?> (<?= Helper::e($st['email']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($filterAssessmentId > 0): ?>
                    <a href="?student_id=<?= $studentId ?>" class="btn btn-xs btn-outline-secondary">Show All Quizzes</a>
                <?php endif; ?>
            </form>
        <?php elseif ($filterAssessmentId > 0): ?>
            <div class="no-print" style="margin-bottom:14px;">
                <a href="/student/performance" class="btn btn-xs btn-outline-secondary">← Show All Quizzes</a>
            </div>
        <?php endif; ?>

        <!-- SUMMARY KPI CARDS -->
        <div class="grid grid-4" style="grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap:14px; margin-bottom:22px;">
            <div class="stat" style="border-left-color:#2563EB;">
                <span class="ico">📝</span>
                <span class="n"><?= $quizzesCount ?></span>
                <span class="l">Quizzes Completed</span>
            </div>
            <?php $pendingRevealOnly = ($quizzesCount > 0 && empty($unlockedPcts)); ?>
            <div class="stat" style="border-left-color:#FF7A18;">
                <span class="ico">📈</span>
                <span class="n"<?= $pendingRevealOnly ? ' style="font-size:18px;"' : '' ?>><?= $pendingRevealOnly ? '⏳ Tomorrow' : ($avgPct . '%') ?></span>
                <span class="l">Average Score</span>
            </div>
            <div class="stat" style="border-left-color:#16A34A;">
                <span class="ico">🏆</span>
                <span class="n"<?= $pendingRevealOnly ? ' style="font-size:18px;"' : '' ?>><?= $pendingRevealOnly ? '⏳ Tomorrow' : ($bestPct . '%') ?></span>
                <span class="l">Best Score</span>
            </div>
            <div class="stat" style="border-left-color:#7C3AED;">
                <span class="ico">🎯</span>
                <span class="n"<?= $pendingRevealOnly ? ' style="font-size:18px;"' : '' ?>><?= $pendingRevealOnly ? '⏳ Tomorrow' : ($accuracyPct . '%') ?></span>
                <span class="l">
                    Question Accuracy
                    <?php if ($trendDelta !== null): ?>
                        <span style="display:block; font-size:11px; margin-top:2px; color:<?= $trendDelta >= 0 ? '#16A34A' : '#DC2626' ?>;">
                            <?= $trendDelta >= 0 ? '▲ +' : '▼ ' ?><?= $trendDelta ?>% since 1st quiz
                        </span>
                    <?php endif; ?>
                </span>
            </div>
        </div>

        <!-- SEASON POINTS & BADGES -->
        <div class="card" style="padding:18px; margin-bottom:22px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                <div>
                    <h2 style="margin:0; font-size:17px;">🏅 Season Points &amp; Badges (<?= (int)$seasonSummary['current_year'] ?>)</h2>
                    <p class="muted" style="margin:2px 0 0; font-size:12.5px;">
                        Current Season: <strong><?= (float)$seasonSummary['current_points'] ?> pts</strong>
                        <?= !empty($seasonSummary['current_rank']) ? ' (Rank #' . (int)$seasonSummary['current_rank'] . ' of ' . (int)$seasonSummary['total_players'] . ')' : '' ?>
                        • Last Season (<?= (int)$seasonSummary['current_year'] - 1 ?>): <strong><?= (float)$seasonSummary['last_season_points'] ?> pts</strong>
                        • Best Season: <strong><?= (float)$seasonSummary['best_season_points'] ?> pts</strong><?= !empty($seasonSummary['best_season_year']) ? ' (' . (int)$seasonSummary['best_season_year'] . ')' : '' ?>
                    </p>
                </div>
            </div>
            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(190px, 1fr)); gap:10px;">
                <?php foreach ($seasonBadgeInfo['unlocked'] as $ub): ?>
                    <div style="display:flex; align-items:center; gap:10px; padding:10px; border-radius:10px; border:1.5px solid <?= !empty($ub['equipped']) ? '#FF7A18' : 'var(--il-border)' ?>; background:<?= !empty($ub['equipped']) ? '#FFF7ED' : 'var(--surface-0)' ?>;">
                        <?= \App\SeasonBadges::renderBadgeSvg((string)$ub['key'], $ub['year'] ?? null, 44) ?>
                        <div style="min-width:0; flex:1;">
                            <div style="font-weight:800; font-size:12.5px;"><?= Helper::e($ub['title']) ?></div>
                            <div class="muted" style="font-size:11px;"><?= Helper::e($ub['desc']) ?></div>
                            <?php if ($role === 'student'): ?>
                                <?php if (!empty($ub['equipped'])): ?>
                                    <span class="badge badge-primary" style="font-size:10px; margin-top:4px;">✓ Equipped</span>
                                <?php else: ?>
                                    <form method="post" class="no-print" style="margin:4px 0 0;">
                                        <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                                        <input type="hidden" name="action" value="equip_badge">
                                        <input type="hidden" name="badge_key" value="<?= Helper::e((string)$ub['key']) ?>">
                                        <button type="submit" class="btn btn-xs btn-outline-primary" style="font-size:10.5px; padding:2px 8px;">Equip Badge</button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php foreach ($seasonBadgeInfo['locked'] as $lb): ?>
                    <div style="display:flex; align-items:center; gap:10px; padding:10px; border-radius:10px; border:1px dashed var(--il-border); opacity:0.55;">
                        <?= \App\SeasonBadges::renderBadgeSvg((string)$lb['key'], null, 44) ?>
                        <div style="min-width:0; flex:1;">
                            <div style="font-weight:700; font-size:12.5px;">🔒 <?= Helper::e($lb['title']) ?></div>
                            <div class="muted" style="font-size:11px;"><?= Helper::e($lb['desc']) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- GRAPH OF IMPROVEMENT -->
        <div class="card" style="padding:20px; margin-bottom:24px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
                <div>
                    <h2 style="margin:0; font-size:17px;">📈 Improvement Over Time</h2>
                    <p class="muted" style="margin:2px 0 0; font-size:12.5px;">Chronological score percentage across completed quizzes.</p>
                </div>
                <?php if ($trendDelta !== null): ?>
                    <span class="badge" style="background:<?= $trendDelta >= 0 ? '#DCFCE7' : '#FEE2E2' ?>; color:<?= $trendDelta >= 0 ? '#166534' : '#991B1B' ?>; font-weight:700;">
                        <?= $trendDelta >= 0 ? '📈 Improving (+' . $trendDelta . '%)' : '📉 ' . $trendDelta . '%' ?>
                    </span>
                <?php endif; ?>
            </div>
            <?php if (empty($chartPcts)): ?>
                <p class="muted" style="margin:0; padding:18px 0; text-align:center;">No evaluated quiz scores available to plot yet.</p>
            <?php else: ?>
                <div style="height:260px; position:relative;">
                    <canvas id="perfChart"></canvas>
                </div>
            <?php endif; ?>
        </div>

        <!-- QUESTION-BY-QUESTION BREAKDOWN -->
        <h2 style="font-size:18px; margin:0 0 12px;">📋 Quiz &amp; Answer Breakdown (<?= count($displayQuizzes) ?>)</h2>
        <?php if (empty($displayQuizzes)): ?>
            <div class="card" style="padding:28px; text-align:center;">
                <p class="muted" style="margin:0;">No quiz submissions found yet.</p>
            </div>
        <?php else: ?>
            <div style="display:grid; gap:18px;">
                <?php foreach ($displayQuizzes as $qz): ?>
                    <div class="card perf-quiz-card" style="padding:20px;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:12px;">
                            <div>
                                <div style="display:flex; gap:6px; flex-wrap:wrap; margin-bottom:6px;">
                                    <span class="badge badge-primary"><?= Helper::e($qz['course_title'] ?: $qz['subject_name']) ?></span>
                                    <?php if ($qz['folder_name'] !== ''): ?>
                                        <span class="badge" style="background:#F1F5F9; color:#475569;">📁 <?= Helper::e($qz['folder_name']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!$qz['locked'] && !empty($courseRankMap[$qz['course_id']])): ?>
                                        <?php $rkInfo = $courseRankMap[$qz['course_id']]; ?>
                                        <span class="badge" style="background:#FEF3C7; color:#92400E; font-weight:700;">🏅 Rank #<?= (int)$rkInfo['rank'] ?> of <?= (int)$rkInfo['total'] ?></span>
                                    <?php endif; ?>
                                </div>
                                <h3 style="margin:0; font-size:17px;"><?= Helper::e($qz['title']) ?></h3>
                                <div class="muted" style="font-size:12.5px; margin-top:2px;">
                                    Submitted: <?= $qz['submitted_at'] ? date('d M Y, h:i A', strtotime($qz['submitted_at'])) : '—' ?>
                                </div>
                            </div>

                            <?php if ($qz['locked']): ?>
                                <span class="badge badge-info" style="font-size:12.5px; padding:6px 12px;">⏳ Answers &amp; Score Unlock Tomorrow</span>
                            <?php else: ?>
                                <div style="text-align:right;">
                                    <div style="font-size:22px; font-weight:800; font-family:'JetBrains Mono', monospace; color:var(--il-primary);">
                                        <?= $qz['score_obtained'] !== null ? ($qz['score_obtained'] . ' / ' . $qz['total_marks']) : 'Pending Grading' ?>
                                        <?php if ($qz['pct'] !== null): ?>
                                            <span style="font-size:14px; color:<?= $qz['pct'] >= 50 ? '#16A34A' : '#DC2626' ?>;">(<?= $qz['pct'] ?>%)</span>
                                        <?php endif; ?>
                                    </div>
                                    <div style="font-size:12px; margin-top:4px; display:flex; gap:8px; justify-content:flex-end;">
                                        <span style="color:#16A34A; font-weight:700;">✓ <?= $qz['correct_count'] ?> Correct</span>
                                        <span style="color:#DC2626; font-weight:700;">✗ <?= $qz['wrong_count'] ?> Wrong</span>
                                        <span style="color:#64748B;">— <?= $qz['skipped_count'] ?> Skipped</span>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if (!$qz['locked'] && !empty($qz['questions'])): ?>
                            <div style="overflow-x:auto; margin-top:10px;">
                                <table class="table" style="width:100%; border-collapse:collapse; font-size:13px; margin:0;">
                                    <thead>
                                        <tr style="background:var(--surface-0); border-bottom:1px solid var(--il-border); text-align:left; font-size:11px; text-transform:uppercase; color:var(--il-muted);">
                                            <th style="padding:9px 10px; width:42px;">#</th>
                                            <th style="padding:9px 10px;">Question</th>
                                            <th style="padding:9px 10px;">Your Answer</th>
                                            <th style="padding:9px 10px;">Correct Answer</th>
                                            <th style="padding:9px 10px; width:95px;">Result</th>
                                            <th style="padding:9px 10px; width:70px; text-align:right;">Marks</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($qz['questions'] as $qr): ?>
                                            <?php
                                                $ansColor = $qr['status'] === 'correct' ? '#166534' : ($qr['status'] === 'wrong' ? '#991B1B' : '#475569');
                                                $ansBg    = $qr['status'] === 'correct' ? '#DCFCE7' : ($qr['status'] === 'wrong' ? '#FEE2E2' : '#F1F5F9');
                                            ?>
                                            <tr class="perf-q-row" style="border-bottom:1px solid var(--il-border); vertical-align:top;">
                                                <td style="padding:9px 10px; font-weight:700;">Q<?= (int)$qr['num'] ?></td>
                                                <td style="padding:9px 10px;">
                                                    <div style="font-weight:600; color:var(--il-text);"><?= nl2br(Helper::e($qr['question_text'])) ?></div>
                                                    <?php if ($qr['explanation'] !== ''): ?>
                                                        <div class="muted" style="font-size:12px; margin-top:4px;">💡 <?= Helper::e($qr['explanation']) ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="padding:9px 10px;">
                                                    <span style="display:inline-block; padding:3px 8px; border-radius:6px; font-weight:600; background:<?= $ansBg ?>; color:<?= $ansColor ?>;">
                                                        <?= $qr['student_answer'] !== '' ? Helper::e($qr['student_answer']) : 'Not Answered' ?>
                                                    </span>
                                                </td>
                                                <td style="padding:9px 10px; font-weight:600; color:#166534;">
                                                    <?= $qr['correct_answer'] !== '' ? Helper::e($qr['correct_answer']) : '—' ?>
                                                </td>
                                                <td style="padding:9px 10px; font-weight:700; color:<?= $ansColor ?>;">
                                                    <?php if ($qr['status'] === 'correct'): ?>✓ Correct
                                                    <?php elseif ($qr['status'] === 'wrong'): ?>✗ Wrong
                                                    <?php elseif ($qr['status'] === 'manual'): ?>⏳ Manual
                                                    <?php else: ?>— Skipped
                                                    <?php endif; ?>
                                                </td>
                                                <td style="padding:9px 10px; text-align:right; font-family:'JetBrains Mono', monospace; font-weight:700;">
                                                    <?= $qr['earned'] !== null ? ($qr['earned'] . '/' . $qr['marks']) : ('/' . $qr['marks']) ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                        <?php if (!$qz['locked'] && $qz['teacher_feedback'] !== ''): ?>
                            <div style="margin-top:12px; padding:10px 14px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:8px; font-size:12.5px;">
                                <strong>Remarks:</strong> <?= nl2br(Helper::e($qz['teacher_feedback'])) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
(function () {
    const canvas = document.getElementById('perfChart');
    if (canvas && typeof Chart !== 'undefined') {
        const meta = <?= json_encode($chartMeta, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        new Chart(canvas, {
            type: 'line',
            data: {
                labels: <?= json_encode($chartLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
                datasets: [{
                    label: 'Score (%)',
                    data: <?= json_encode($chartPcts) ?>,
                    borderColor: '#FF7A18',
                    backgroundColor: 'rgba(255, 122, 24, 0.14)',
                    pointBackgroundColor: '#FF7A18',
                    pointRadius: 5,
                    pointHoverRadius: 7,
                    borderWidth: 2.5,
                    fill: true,
                    tension: 0.28
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: { beginAtZero: true, max: 100, ticks: { callback: v => v + '%' } }
                },
                plugins: {
                    tooltip: {
                        callbacks: {
                            afterLabel: function(ctx) {
                                const m = meta[ctx.dataIndex];
                                return m ? (m.title + ' — ' + m.score + '/' + m.total + ' (' + m.date + ')') : '';
                            }
                        }
                    }
                }
            }
        });
    }
})();

function downloadPerformanceCSV() {
    const headers = ['Quiz', 'Course/Subject', 'Submitted At', 'Score', 'Total Marks', 'Percentage', 'Q#', 'Question', 'Your Answer', 'Correct Answer', 'Result', 'Marks'];
    const rows = <?= json_encode($csvRows, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const esc = v => '"' + String(v ?? '').replace(/"/g, '""').replace(/(\r\n|\n|\r)/gm, ' ') + '"';
    const csv = [headers.map(esc).join(',')].concat(rows.map(r => r.map(esc).join(','))).join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = <?= json_encode('Performance_Report_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $studentName) . '_' . date('Y-m-d') . '.csv') ?>;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
}
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>
