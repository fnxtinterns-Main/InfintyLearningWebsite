<?php
use App\Auth;
use App\Helper;
use App\Aiverse;
use App\AcademicAssessment;
use App\Database;
use App\Session;

Auth::requireRole('student');
$user = Auth::user();
$studentId = (int)$user['id'];
$schoolId  = (int)($user['school_id'] ?? 0);
$student   = Auth::findStudentByUserId($studentId);
$displayName = trim((string)($student['full_name'] ?? '')) ?: $user['email'];

AcademicAssessment::ensureTable();
$db = Database::connect();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'equip_badge') {
    if (Session::verifyCsrf($_POST['csrf'] ?? null)) {
        \App\SeasonBadges::equipBadge($studentId, $schoolId, trim((string)($_POST['badge_key'] ?? '')));
    }
    Helper::redirect('/dashboard');
}

$seasonInfo = \App\SeasonBadges::getStudentBadges($studentId, $schoolId, true);
$seasonSummary = $seasonInfo['summary'];
$equippedBadgeKey = $seasonInfo['equipped'];

// Starred / Featured courses (include upcoming non-expired courses; fall back to all published courses if none starred)
$featuredCourses = Aiverse::getCourses('published', $schoolId, true, false);
if (empty($featuredCourses)) {
    $featuredCourses = Aiverse::getCourses('published', $schoolId, false, false);
}
$todayDate = date('Y-m-d');
$featuredCourses = array_values(array_filter($featuredCourses, static function ($c) use ($todayDate) {
    return empty($c['active_until']) || $c['active_until'] >= $todayDate;
}));

// Enrolled courses & quizzes inside those courses
$enrollments = Aiverse::getStudentEnrollments($studentId);
$enrolledIds = array_map('intval', array_column($enrollments, 'course_id'));

// All quizzes played by this student
$playedStmt = $db->prepare("
    SELECT sub.assessment_id, sub.score_obtained, sub.status, sub.submitted_at,
           aa.title, aa.total_marks, aa.course_id, aa.folder_name, ac.title AS course_title
    FROM assessment_submissions sub
    JOIN academic_assessments aa ON aa.id = sub.assessment_id
    LEFT JOIN aiverse_courses ac ON ac.id = aa.course_id
    WHERE sub.student_user_id = ? AND sub.status IN ('submitted','evaluated','late')
    ORDER BY sub.submitted_at DESC
");
$playedStmt->execute([$studentId]);
$playedQuizzes = $playedStmt->fetchAll();
$playedMap = [];
foreach ($playedQuizzes as $pq) {
    $playedMap[(int)$pq['assessment_id']] = $pq;
}
$quizzesAttended = count($playedQuizzes);

// Enrolled course quizzes + Next Quiz + Course Leaderboards
$courseQuizzes = [];
$courseLeaderboards = [];
$courseLockMap = [];
$nextQuiz = null;

if (!empty($enrolledIds)) {
    $in = implode(',', array_fill(0, count($enrolledIds), '?'));
    $lockStmt = $db->prepare("SELECT id, fee, quiz_live_at FROM aiverse_courses WHERE id IN ($in)");
    $lockStmt->execute($enrolledIds);
    foreach ($lockStmt->fetchAll() as $lk) {
        $isLocked = ((float)$lk['fee'] > 0 && !empty($lk['quiz_live_at']) && strtotime($lk['quiz_live_at']) > time());
        $courseLockMap[(int)$lk['id']] = [
            'locked'  => $isLocked,
            'live_at' => $lk['quiz_live_at'] ?? null,
        ];
    }

    $qStmt = $db->prepare("
        SELECT id, course_id, folder_name, title, duration_minutes, per_question_seconds, total_marks
        FROM academic_assessments
        WHERE course_id IN ($in) AND status = 'published'
        ORDER BY COALESCE(folder_name, 'General') ASC, id ASC
    ");
    $qStmt->execute($enrolledIds);
    foreach ($qStmt->fetchAll() as $qz) {
        $qzCourseId = (int)$qz['course_id'];
        $courseQuizzes[$qzCourseId][$qz['folder_name'] ?: 'General'][] = $qz;
        $isCourseLocked = !empty($courseLockMap[$qzCourseId]['locked']);
        if ($nextQuiz === null && !$isCourseLocked && !isset($playedMap[(int)$qz['id']])) {
            $nextQuiz = $qz;
        }
    }

    // Per-course leaderboard (Top 3 public + logged-in student's own rank)
    $myCourseRanks = [];
    $lbStmt = $db->prepare("
        SELECT sub.student_user_id,
               COALESCE(st.full_name, u.email) AS student_name,
               COUNT(DISTINCT sub.assessment_id) AS attempts,
               ROUND(SUM(COALESCE(sub.score_obtained, 0)), 1) AS total_score
        FROM assessment_submissions sub
        JOIN academic_assessments aa ON aa.id = sub.assessment_id
        JOIN users u ON u.id = sub.student_user_id
        LEFT JOIN students st ON st.user_id = sub.student_user_id
        WHERE aa.course_id = ? AND sub.status IN ('submitted','evaluated','late') AND DATE(sub.submitted_at) < CURDATE()
        GROUP BY sub.student_user_id, student_name
        ORDER BY total_score DESC, attempts DESC
    ");
    foreach ($enrolledIds as $ecid) {
        $lbStmt->execute([$ecid]);
        $allRows = $lbStmt->fetchAll();
        $courseLeaderboards[$ecid] = array_slice($allRows, 0, 3);
        foreach ($allRows as $idx => $r) {
            if ((int)$r['student_user_id'] === $studentId) {
                $myCourseRanks[$ecid] = [
                    'rank'          => $idx + 1,
                    'attempts'      => (int)$r['attempts'],
                    'total_score'   => (float)$r['total_score'],
                    'total_players' => count($allRows),
                ];
                break;
            }
        }
    }
}

$pendingSlotReqs = [];
if (!empty($enrolledIds)) {
    try {
        $srStmt = $db->prepare("SELECT course_id, requested_slot FROM aiverse_slot_requests WHERE student_user_id = ? AND status = 'pending'");
        $srStmt->execute([$studentId]);
        foreach ($srStmt->fetchAll() as $sr) {
            $pendingSlotReqs[(int)$sr['course_id']] = (string)$sr['requested_slot'];
        }
    } catch (\Throwable $e) {}
}

$pageTitle = 'QuizWiz Student Dashboard — Infinity Learning';
require \App\Helper::view('layouts/header.php');
?>
<section class="section-sm">
    <div class="container">
        <div class="dashboard-header" style="margin-bottom:20px;">
            <div>
                <span class="kicker">⚡ QUIZWIZ STUDENT PORTAL</span>
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                    <h1 style="margin:2px 0 0;">Welcome back, <?= Helper::e($displayName) ?></h1>
                    <?php if (!empty($equippedBadgeKey)): ?>
                        <span title="<?= Helper::e(\App\SeasonBadges::badgeMeta($equippedBadgeKey)['title']) ?>"><?= \App\SeasonBadges::renderBadgeSvg($equippedBadgeKey, null, 38) ?></span>
                    <?php endif; ?>
                </div>
                <p class="muted">Featured courses, your season points (Jan–Dec <?= (int)$seasonSummary['current_year'] ?>), leaderboards, and free daily quizzes.</p>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="/student/performance" class="btn btn-outline-primary">📊 Performance Report</a>
                <a href="/quizwiz/courses" class="btn btn-primary">🛒 Browse Store</a>
                <a href="/quizwiz/daily-quiz" class="btn btn-outline-primary">⚡ Free Daily Quiz</a>
                <a href="/quizwiz/puzzles" class="btn btn-outline-secondary">🧩 Brain Puzzles</a>
            </div>
        </div>

        <!-- STUDENT PROGRESS KPI BAR -->
        <div class="grid grid-4" style="grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap:14px; margin-bottom:24px;">
            <div class="stat" style="border-left-color:#16A34A;">
                <span class="ico">✅</span>
                <span class="n"><?= $quizzesAttended ?></span>
                <span class="l">Quizzes Attended</span>
            </div>
            <div class="stat" style="border-left-color:#0EA5E9;">
                <span class="ico">💎</span>
                <span class="n"><?= (float)$seasonSummary['current_points'] ?></span>
                <span class="l">
                    <?= (int)$seasonSummary['current_year'] ?> Season Points
                    <span style="display:block; font-size:11px; color:var(--il-muted);">
                        Last: <?= (float)$seasonSummary['last_season_points'] ?> · Best: <?= (float)$seasonSummary['best_season_points'] ?>
                    </span>
                </span>
            </div>
            <div class="stat" style="border-left-color:#2563EB;">
                <span class="ico">📚</span>
                <span class="n"><?= count($enrollments) ?></span>
                <span class="l">Enrolled Courses</span>
            </div>
            <div class="stat" style="border-left-color:#FF7A18;">
                <span class="ico">⏭️</span>
                <?php if ($nextQuiz): ?>
                    <span class="n" style="font-size:15px; line-height:1.25;"><?= Helper::e(mb_strimwidth($nextQuiz['title'], 0, 28, '...')) ?></span>
                    <a href="/student/assessment/take?id=<?= (int)$nextQuiz['id'] ?>" class="btn btn-xs btn-primary" style="margin-top:6px;">Start Next Quiz →</a>
                <?php else: ?>
                    <span class="n" style="font-size:16px;">All Caught Up</span>
                    <span class="l">No pending course quizzes</span>
                <?php endif; ?>
            </div>
        </div>

        <!-- MAIN SEASON LEADERBOARD (TOP 3 ONLY + PERSONAL RANK) -->
        <div class="card" style="padding:18px; margin-bottom:24px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
                <div>
                    <h2 style="margin:0; font-size:1.15rem;">🏆 <?= (int)$seasonSummary['current_year'] ?> Main Season Leaderboard (Top 3)</h2>
                    <p class="muted" style="margin:2px 0 0; font-size:12.5px;">Accumulated quiz marks from Jan 1 – Dec 31 (resets Jan 1). Rank 1: Diamond · Rank 2: Ruby · Rank 3: Emerald.</p>
                </div>
                <a href="/student/performance" class="btn btn-xs btn-outline-primary">Change Badge &amp; Profile →</a>
            </div>
            <?php if (empty($seasonSummary['top3'])): ?>
                <p class="muted" style="margin:0; font-size:13px;">No season points recorded yet for <?= (int)$seasonSummary['current_year'] ?>.</p>
            <?php else: ?>
                <div class="grid grid-3" style="gap:12px;">
                    <?php foreach ($seasonSummary['top3'] as $idx => $top): ?>
                        <?php
                            $rk = $idx + 1;
                            $isMeTop = ((int)$top['student_user_id'] === $studentId);
                            $rkTitles = [1 => 'Diamond · Rank 1', 2 => 'Ruby · Rank 2', 3 => 'Emerald · Rank 3'];
                        ?>
                        <div style="display:flex; align-items:center; gap:12px; padding:12px; background:<?= $isMeTop ? '#FEF3C7' : 'var(--surface-0)' ?>; border:1px solid var(--il-border); border-radius:12px;">
                            <?= \App\SeasonBadges::renderBadgeSvg('rank_' . $rk, (int)$seasonSummary['current_year'], 52) ?>
                            <div style="min-width:0; flex:1;">
                                <div style="font-size:11px; font-weight:800; color:var(--il-primary); text-transform:uppercase;"><?= $rkTitles[$rk] ?></div>
                                <div style="font-weight:800; font-size:14.5px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                                    <?= Helper::e($top['student_name']) ?><?= $isMeTop ? ' (You)' : '' ?>
                                </div>
                                <div class="muted" style="font-size:12px;">
                                    <strong><?= (float)$top['total_points'] ?> pts</strong> · <?= (int)$top['quizzes_count'] ?> quizzes
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if (!empty($seasonSummary['current_rank']) && $seasonSummary['current_rank'] > 3): ?>
                    <div style="margin-top:12px; padding:10px 14px; background:#FEF3C7; border-radius:10px; font-size:13px; font-weight:700; display:flex; justify-content:space-between; align-items:center;">
                        <span>Your Season Rank (visible only to you): #<?= (int)$seasonSummary['current_rank'] ?> of <?= (int)$seasonSummary['total_players'] ?></span>
                        <span><?= (float)$seasonSummary['current_points'] ?> pts</span>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <!-- NATT DIAGNOSTIC & IMPROVEMENT SYSTEM -->
        <?php $latestNatt = \App\NattDiagnostic::getLatestForStudent($db, $studentId); ?>
        <div class="card" style="padding:18px 20px; margin-bottom:24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; border-left:4px solid #EA580C;">
            <div>
                <div style="font-size:11px; font-weight:800; color:#EA580C; text-transform:uppercase;">📊 NATT Diagnostic Assessment (Group C)</div>
                <?php if ($latestNatt): ?>
                    <h3 style="margin:4px 0 2px; font-size:16px;">Latest Score: <?= Helper::e((string)$latestNatt['total_obtained']) ?> / 500 (<?= Helper::e((string)$latestNatt['overall_percentage']) ?>%)</h3>
                    <p class="muted" style="margin:0; font-size:13px;">Assessed on <?= Helper::e((string)$latestNatt['assessed_at']) ?> · View your Skills vs. Scores graph, improvement plan &amp; next quiz.</p>
                <?php else: ?>
                    <h3 style="margin:4px 0 2px; font-size:16px;">Personalized Diagnostic &amp; Improvement Report</h3>
                    <p class="muted" style="margin:0; font-size:13px;">Check your 5-skill NATT performance profile, target bands, and recommended quizzes.</p>
                <?php endif; ?>
            </div>
            <a href="/natt-report" class="btn btn-primary btn-sm">📊 Open NATT Report →</a>
        </div>

        <!-- WRITTEN COMMUNICATION ASSESSMENT (INDEPENDENT) -->
        <?php $latestWc = \App\WrittenCommunication::getLatestForStudent($db, $studentId); ?>
        <div class="card" style="padding:18px 20px; margin-bottom:24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; border-left:4px solid #4F46E5;">
            <div>
                <div style="font-size:11px; font-weight:800; color:#4F46E5; text-transform:uppercase;">✍️ Written Communication Assessment (Group C · Independent)</div>
                <?php if ($latestWc): ?>
                    <?php
                    $wcStatus = (string)($latestWc['status'] ?? '');
                    $wcScoreLabel = $wcStatus === 'evaluated'
                        ? (string)$latestWc['total_score'] . ' / 100 (' . (string)$latestWc['overall_percentage'] . '%)'
                        : ($wcStatus === 'pending_review' ? 'Pending Teacher Review (Obj: ' . (string)$latestWc['objective_score'] . ')' : 'In Progress');
                    ?>
                    <h3 style="margin:4px 0 2px; font-size:16px;"><?= Helper::e($wcScoreLabel) ?><?php if ($wcStatus === 'evaluated' && !empty($latestWc['performance_band'])): ?> · <?= Helper::e((string)$latestWc['performance_band']) ?><?php endif; ?></h3>
                    <p class="muted" style="margin:0; font-size:13px;">6-section evaluation (100 marks · 90 mins): Vocabulary, Grammar, Comprehension, Written Expression, Practical &amp; Critical Expression.</p>
                <?php else: ?>
                    <h3 style="margin:4px 0 2px; font-size:16px;">Evaluate Your Written Communication Skills</h3>
                    <p class="muted" style="margin:0; font-size:13px;">6-section assessment (100 marks · 90 mins) covering objective &amp; descriptive writing with rubric feedback.</p>
                <?php endif; ?>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="/written-communication" class="btn btn-primary btn-sm" style="background:#4F46E5; border-color:#4F46E5;">✍️ Take Assessment</a>
                <a href="/written-communication/report" class="btn btn-outline btn-sm">📄 View Report</a>
            </div>
        </div>

        <!-- COMBINED STUDENT DEVELOPMENT OVERVIEW (SEPARATE SCORES) -->
        <div class="card" style="padding:18px 20px; margin-bottom:24px;">
            <div style="font-size:11px; font-weight:800; color:var(--text-muted,#64748b); text-transform:uppercase; margin-bottom:10px;">🧭 Combined Student Development Overview (Separate Assessments)</div>
            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(240px,1fr)); gap:14px;">
                <div style="padding:12px 14px; border:1px solid var(--border-color,#e2e8f0); border-radius:10px;">
                    <div style="font-size:12px; font-weight:700; color:#EA580C;">A. NATT Diagnostic Assessment</div>
                    <div style="font-size:18px; font-weight:800; margin:4px 0;"><?= $latestNatt ? Helper::e((string)$latestNatt['overall_percentage']) . '%' : 'Not Attempted' ?></div>
                    <div class="muted" style="font-size:12px;">5 Aptitude Skills · Max 500 Marks<?= $latestNatt ? ' (' . Helper::e((string)$latestNatt['total_obtained']) . '/500)' : '' ?></div>
                </div>
                <div style="padding:12px 14px; border:1px solid var(--border-color,#e2e8f0); border-radius:10px;">
                    <div style="font-size:12px; font-weight:700; color:#4F46E5;">B. Written Communication Assessment</div>
                    <div style="font-size:18px; font-weight:800; margin:4px 0;"><?= ($latestWc && ($latestWc['status'] ?? '') === 'evaluated') ? Helper::e((string)$latestWc['overall_percentage']) . '%' : ($latestWc ? Helper::e(ucfirst(str_replace('_', ' ', (string)$latestWc['status']))) : 'Not Attempted') ?></div>
                    <div class="muted" style="font-size:12px;">6 Writing Sections · Max 100 Marks<?= ($latestWc && ($latestWc['status'] ?? '') === 'evaluated') ? ' (' . Helper::e((string)$latestWc['total_score']) . '/100)' : '' ?></div>
                </div>
            </div>
        </div>

        <!-- AIQC 2027 OFFICIAL CHAMPIONSHIP VERIFICATION -->
        <?php
        $aiqcDetail  = \App\AiqcVerification::getStudentVerification($db, $studentId);
        $aiqcVer     = $aiqcDetail['verification'] ?? null;
        $aiqcStatus  = $aiqcVer ? (string)$aiqcVer['status'] : 'not_submitted';
        $aiqcMeta    = \App\AiqcVerification::statusMeta($aiqcStatus);
        $aiqcSummary = \App\AiqcVerification::getStudentChampionshipSummary($db, $studentId);
        ?>
        <div class="card" style="padding:18px 20px; margin-bottom:24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; border-left:4px solid #059669;">
            <div>
                <div style="font-size:11px; font-weight:800; color:#059669; text-transform:uppercase;">🏆 All India Quiz Championship 2027</div>
                <div style="margin:4px 0 4px; display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span style="padding:3px 10px; border-radius:999px; font-size:12px; font-weight:700; background:<?= Helper::e($aiqcMeta['bg']) ?>; color:<?= Helper::e($aiqcMeta['text']) ?>;">
                        <?= Helper::e($aiqcMeta['label']) ?>
                    </span>
                    <?php if ($aiqcSummary['eligible']): ?>
                        <strong style="font-size:14px; color:#065F46;">Official Points: <?= (int)$aiqcSummary['total_points'] ?> · Accuracy: <?= Helper::e((string)$aiqcSummary['overall_accuracy']) ?>%</strong>
                    <?php endif; ?>
                </div>
                <p class="muted" style="margin:0; font-size:13px;">
                    <?= $aiqcSummary['eligible']
                        ? 'Your AIQC 2027 purchase is verified. Daily & Weekly quiz scores count toward the official championship leaderboard.'
                        : 'Play Daily & Weekly quizzes for free in practice mode, or submit your AIQC purchase details for manual admin verification.' ?>
                </p>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="/#aiqc-2027" class="btn btn-sm btn-outline">🏆 AIQC 2027 Program</a>
                <a href="/all-india-quiz-championship-2027/verify-purchase" class="btn btn-primary btn-sm" style="background:#059669; border-color:#059669;">🏆 <?= $aiqcVer ? 'Verification Status' : 'Verify AIQC Purchase' ?></a>
                <a href="/daily-quiz?mode=daily" class="btn btn-outline btn-sm">⚡ Daily Quiz</a>
                <a href="/daily-quiz?mode=weekly" class="btn btn-outline btn-sm">📅 Weekly Quiz</a>
            </div>
        </div>

        <!-- AIQC 2027 COURSE HIERARCHY & CENTRALIZED PURCHASE HISTORY -->
        <?php $aiqcOverview = \App\AiqcCourseManager::getStudentAiqcOverview($db, $studentId); ?>
        <div class="card" style="padding:18px 20px; margin-bottom:24px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                <div style="display:flex; align-items:center; gap:12px;">
                    <img src="<?= Helper::e(\App\AiqcCourseManager::getCourseBannerUrl((int)$aiqcOverview['parent']['id'])) ?>&amp;v=<?= md5((string)($aiqcOverview['parent']['banner_storage_path'] ?? $aiqcOverview['parent']['thumbnail_url'] ?? 'def')) ?>" alt="<?= Helper::e((string)$aiqcOverview['parent']['title']) ?>" style="width:76px; height:44px; object-fit:cover; border-radius:8px; border:1px solid var(--il-border,#E5E7EB); background:#0f172a;">
                    <div>
                        <div style="font-size:11px; font-weight:800; color:#D97706; text-transform:uppercase;">📚 AIQC 2027 Course Hierarchy &amp; Purchases</div>
                        <h3 style="margin:2px 0 0; font-size:16px;"><?= Helper::e((string)$aiqcOverview['parent']['title']) ?></h3>
                    </div>
                </div>
                <a href="/#aiqc-2027" class="btn btn-sm btn-outline">View All 12 Challengers →</a>
            </div>

            <?php if ($aiqcOverview['has_annual']): ?>
                <div style="padding:10px 12px; background:#ECFDF5; color:#065F46; border-radius:8px; font-size:13px; margin-bottom:12px;">
                    <strong>✓ Annual AIQC 2027 Package Active:</strong> All 12 Monthly Challenger courses (Jan–Dec 2027) are unlocked.
                </div>
            <?php elseif ($aiqcOverview['owned_monthly_id']): ?>
                <div style="padding:10px 12px; background:#EFF6FF; color:#1E40AF; border-radius:8px; font-size:13px; margin-bottom:12px;">
                    You own 1 Monthly Challenger course. Remaining individual monthly Challengers are locked; you may upgrade to the <a href="/#aiqc-2027" style="font-weight:700; text-decoration:underline;">Annual AIQC 2027 Package</a>.
                </div>
            <?php endif; ?>

            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); gap:8px; margin-bottom:14px;">
                <?php foreach ($aiqcOverview['children'] as $ch):
                    $cid = (int)$ch['id'];
                    $inc = $aiqcOverview['has_annual'] || in_array($cid, $aiqcOverview['enrolled_ids'], true);
                ?>
                    <div style="padding:8px 10px; border:1px solid var(--il-border,#E5E7EB); border-radius:8px; font-size:12px;">
                        <img src="<?= Helper::e(\App\AiqcCourseManager::getCourseBannerUrl($cid)) ?>&amp;v=<?= md5((string)($ch['banner_storage_path'] ?? $ch['thumbnail_url'] ?? 'def')) ?>" alt="<?= Helper::e((string)$ch['title']) ?>" style="width:100%; aspect-ratio:16/9; object-fit:cover; border-radius:6px; margin-bottom:6px; display:block; background:#0f172a;">
                        <div style="font-weight:700;"><?= Helper::e((string)$ch['title']) ?></div>
                        <div style="color:<?= $inc ? '#059669' : '#6B7280' ?>; font-weight:600;"><?= $inc ? ($aiqcOverview['has_annual'] ? '✓ Included (Annual)' : '✓ Active') : 'Locked' ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if (!empty($aiqcOverview['purchases'])): ?>
                <div style="font-size:12px; font-weight:700; margin-bottom:6px;">Your Purchase History &amp; Receipts</div>
                <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse; font-size:12px;">
                        <thead><tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);"><th style="padding:6px;">Course</th><th style="padding:6px;">Source / Ref</th><th style="padding:6px;">Amount</th><th style="padding:6px;">Status</th><th style="padding:6px;">Receipt</th></tr></thead>
                        <tbody>
                            <?php foreach ($aiqcOverview['purchases'] as $pr): ?>
                                <tr style="border-bottom:1px solid var(--il-border,#E5E7EB);">
                                    <td style="padding:6px;"><?= Helper::e((string)$pr['course_name']) ?></td>
                                    <td style="padding:6px;"><?= Helper::e($pr['payment_source'] === 'classplus' ? 'QUIZWIZ Application' : 'Infinity Learning Website') ?> · <code><?= Helper::e((string)$pr['external_order_id']) ?></code></td>
                                    <td style="padding:6px;">₹<?= number_format((float)$pr['final_amount'], 2) ?></td>
                                    <td style="padding:6px;"><?= Helper::e((string)$pr['payment_status']) ?> / <?= Helper::e((string)$pr['enrollment_status']) ?></td>
                                    <td style="padding:6px;">
                                        <?php if ($pr['payment_status'] === 'paid'): ?>
                                            <a href="/purchase-receipt?id=<?= (int)$pr['id'] ?>" target="_blank" rel="noopener">📄 <?= Helper::e((string)($pr['receipt_number'] ?: 'Download PDF')) ?></a>
                                        <?php else: ?>—<?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- STARRED / FEATURED COURSES (FIFO ORDER) -->
        <h2 style="font-size:1.2rem; margin:0 0 12px;">⭐ Featured Courses</h2>
        <?php if (empty($featuredCourses)): ?>
            <div class="card" style="padding:20px; margin-bottom:24px;">
                <p class="muted" style="margin:0;">No starred courses yet. Visit the <a href="/quizwiz/courses">QuizWiz Store</a> to browse all courses.</p>
            </div>
        <?php else: ?>
            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(275px, 1fr)); gap:16px; margin-bottom:28px;">
                <?php foreach ($featuredCourses as $c): ?>
                    <?php
                        $cid = (int)$c['id'];
                        $price = Aiverse::effectiveFee($c);
                        $isEnrolled = in_array($cid, $enrolledIds, true);
                    ?>
                    <div class="card" style="padding:18px; display:flex; flex-direction:column;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                            <span class="badge" style="background:#FEF3C7; color:#92400E;">⭐ Featured</span>
                            <span class="badge badge-primary"><?= Helper::e($c['duration'] ?? 'Test Series') ?></span>
                        </div>
                        <h3 style="margin:0 0 6px; font-size:17px;"><?= Helper::e($c['title']) ?></h3>
                        <p class="muted" style="font-size:13px; flex:1; margin:0 0 14px;"><?= Helper::e($c['tagline'] ?: '') ?></p>
                        <div style="display:flex; justify-content:space-between; align-items:center; border-top:1px solid var(--il-border); padding-top:12px;">
                            <strong><?= $price > 0 ? '₹' . number_format($price, 2) : 'FREE' ?></strong>
                            <?php if ($isEnrolled): ?>
                                <span class="badge badge-success">Enrolled ✓</span>
                            <?php else: ?>
                                <a href="/quizwiz/courses" class="btn btn-sm btn-primary">Enroll Now →</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- ENROLLED COURSES, QUIZ FOLDERS & PER-COURSE LEADERBOARD -->
        <?php if (!empty($enrollments)): ?>
            <h2 style="font-size:1.2rem; margin:0 0 12px;">📂 My Enrolled Courses &amp; Leaderboards</h2>
            <div style="display:grid; gap:18px; margin-bottom:28px;">
                <?php foreach ($enrollments as $en): ?>
                    <?php
                        $cid = (int)$en['course_id'];
                        $folders = $courseQuizzes[$cid] ?? [];
                        $lb = $courseLeaderboards[$cid] ?? [];
                    ?>
                    <div class="card" style="padding:20px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                            <div>
                                <h3 style="margin:0; font-size:18px;"><?= Helper::e($en['course_title']) ?></h3>
                                <?php
                                    $dashSlotCounts = Aiverse::slotCountsForCourse($cid);
                                    $currSlot = (string)($en['batch_slot'] ?? '');
                                    $currSlotBase = $currSlot !== '' ? trim(explode(' (Batch', $currSlot)[0]) : '';
                                    $inMySlot = Aiverse::isWithinSlot($currSlot);
                                    $pendingReqSlot = $pendingSlotReqs[$cid] ?? '';
                                ?>
                                <?php if ($currSlotBase !== ''): ?>
                                    <div style="margin-top:4px; display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                                        <span class="badge" style="background:<?= $inMySlot ? '#DCFCE7' : '#EEF2FF' ?>; color:<?= $inMySlot ? '#166534' : '#3730A3' ?>; font-weight:700;">
                                            🕒 Allotted Slot: <?= Helper::e($currSlotBase) ?><?= $inMySlot ? ' (Active Now)' : '' ?>
                                        </span>
                                        <?php if ($pendingReqSlot !== ''): ?>
                                            <span class="badge" style="background:#FEF3C7; color:#92400E; font-weight:700;">
                                                ⏳ Requested: <?= Helper::e($pendingReqSlot) ?> (Pending Admin)
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php if ($currSlotBase === ''): ?>
                                <form method="post" action="/aiverse/enroll" style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin:0;">
                                    <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                    <input type="hidden" name="action" value="update_slot">
                                    <input type="hidden" name="course_id" value="<?= $cid ?>">
                                    <span class="muted" style="font-size:12px; font-weight:700;">🕒 Pick Slot:</span>
                                    <select name="batch_slot" class="form-control" style="font-size:12px; padding:4px 8px; width:auto;">
                                        <?php foreach (Aiverse::TIME_SLOTS as $sl): ?>
                                            <?php $isFull = (($dashSlotCounts[$sl] ?? 0) >= 50); ?>
                                            <option value="<?= Helper::e($sl) ?>"<?= $isFull ? ' disabled style="color:#94A3B8; background:#F1F5F9;"' : '' ?>><?= Helper::e($sl) ?><?= $isFull ? ' (Full)' : '' ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-xs btn-primary">Save Slot</button>
                                </form>
                            <?php elseif ($pendingReqSlot === ''): ?>
                                <form method="post" action="/aiverse/enroll" style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin:0;">
                                    <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                    <input type="hidden" name="action" value="request_slot_change">
                                    <input type="hidden" name="course_id" value="<?= $cid ?>">
                                    <select name="batch_slot" class="form-control" style="font-size:12px; padding:4px 8px; width:auto;" required>
                                        <option value="">Request slot change...</option>
                                        <?php foreach (Aiverse::TIME_SLOTS as $sl): ?>
                                            <?php
                                                if ($currSlotBase === $sl) continue;
                                                $isFull = (($dashSlotCounts[$sl] ?? 0) >= 50);
                                            ?>
                                            <option value="<?= Helper::e($sl) ?>"<?= $isFull ? ' disabled style="color:#94A3B8; background:#F1F5F9;"' : '' ?>><?= Helper::e($sl) ?><?= $isFull ? ' (Full)' : '' ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="text" name="reason" class="form-control" placeholder="Reason (optional)" style="font-size:12px; padding:4px 8px; width:140px;">
                                    <button type="submit" class="btn btn-xs btn-outline-primary">Ask Admin</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <div class="grid grid-2" style="gap:18px; align-items:start;">
                            <div>
                                <?php if (empty($folders)): ?>
                                    <p class="muted" style="margin:0; font-size:13px;">No quizzes added to this course yet.</p>
                                <?php else: ?>
                                    <?php foreach ($folders as $fname => $qList): ?>
                                        <div style="margin-bottom:12px;">
                                            <div style="font-weight:700; font-size:13px; color:var(--il-primary); margin-bottom:6px;">📁 <?= Helper::e($fname) ?></div>
                                            <div style="display:grid; gap:6px;">
                                                <?php foreach ($qList as $q): ?>
                                                    <?php $played = $playedMap[(int)$q['id']] ?? null; ?>
                                                    <div style="display:flex; justify-content:space-between; align-items:center; padding:8px 12px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:8px; gap:8px;">
                                                        <div>
                                                            <strong><?= Helper::e($q['title']) ?></strong>
                                                            <div class="muted" style="font-size:11.5px;">⏱ <?= (int)$q['duration_minutes'] ?>m<?= !empty($q['per_question_seconds']) ? ' · ' . (int)$q['per_question_seconds'] . 's/q' : '' ?></div>
                                                        </div>
                                                        <?php if ($played): ?>
                                                            <?php $sameDay = !empty($played['submitted_at']) && date('Y-m-d', strtotime($played['submitted_at'])) >= date('Y-m-d'); ?>
                                                            <?php if ($sameDay): ?>
                                                                <span class="badge badge-info">✅ Saved (Result Tomorrow)</span>
                                                            <?php else: ?>
                                                                <span class="badge badge-success">Score: <?= (float)($played['score_obtained'] ?? 0) ?>/<?= (float)$q['total_marks'] ?></span>
                                                            <?php endif; ?>
                                                        <?php elseif (!empty($courseLockMap[$cid]['locked'])): ?>
                                                            <span class="badge qw-live-countdown" data-live-ts="<?= (int)strtotime($courseLockMap[$cid]['live_at']) ?>" data-quiz-id="<?= (int)$q['id'] ?>" style="background:#FEF3C7; color:#92400E; font-weight:700;">🔒 Live <?= date('d M, h:i A', strtotime($courseLockMap[$cid]['live_at'])) ?></span>
                                                        <?php elseif (empty($inMySlot)): ?>
                                                            <span class="badge" style="background:#F1F5F9; color:#475569; font-weight:700;" title="You can only play during your allotted time slot">🕒 Slot <?= Helper::e($currSlotBase ?: 'Required') ?></span>
                                                        <?php else: ?>
                                                            <a href="/student/assessment/take?id=<?= (int)$q['id'] ?>" class="btn btn-xs btn-primary">Start →</a>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>

                            <!-- COURSE LEADERBOARD (TOP 3) -->
                            <div style="background:var(--surface-0); border:1px solid var(--il-border); border-radius:12px; padding:14px;">
                                <h4 style="margin:0 0 10px; font-size:14px;">🏆 Top 3 Leaderboard</h4>
                                <?php if (empty($lb)): ?>
                                    <p class="muted" style="margin:0; font-size:12.5px;">No attempts recorded in this course yet.</p>
                                <?php else: ?>
                                    <table style="width:100%; border-collapse:collapse; font-size:12.5px;">
                                        <thead>
                                            <tr style="border-bottom:1px solid var(--il-border); text-align:left; color:var(--il-muted);">
                                                <th style="padding:5px 4px;">#</th>
                                                <th style="padding:5px 4px;">Student</th>
                                                <th style="padding:5px 4px; text-align:right;">Quizzes</th>
                                                <th style="padding:5px 4px; text-align:right;">Score</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($lb as $ri => $row): ?>
                                                <?php
                                                    $isMe = ((int)$row['student_user_id'] === $studentId);
                                                    $rankBadge = $ri === 0 ? '🥇' : ($ri === 1 ? '🥈' : ($ri === 2 ? '🥉' : (string)($ri + 1)));
                                                ?>
                                                <tr style="border-bottom:1px solid var(--il-border); <?= $isMe ? 'background:#FEF3C7; font-weight:700;' : '' ?>">
                                                    <td style="padding:6px 4px;"><?= $rankBadge ?></td>
                                                    <td style="padding:6px 4px;"><?= Helper::e($row['student_name']) ?><?= $isMe ? ' (You)' : '' ?></td>
                                                    <td style="padding:6px 4px; text-align:right;"><?= (int)$row['attempts'] ?></td>
                                                    <td style="padding:6px 4px; text-align:right; font-weight:700;"><?= (float)$row['total_score'] ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                    <?php $myRk = $myCourseRanks[$cid] ?? null; if ($myRk && $myRk['rank'] > 3): ?>
                                        <div style="margin-top:10px; padding:8px 10px; background:#FEF3C7; border-radius:8px; font-size:12.5px; font-weight:700; display:flex; justify-content:space-between; align-items:center;">
                                            <span>Your Rank: #<?= (int)$myRk['rank'] ?> <span class="muted" style="font-weight:500;">of <?= (int)$myRk['total_players'] ?></span></span>
                                            <span><?= (float)$myRk['total_score'] ?> pts</span>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- ALL QUIZZES PLAYED HISTORY -->
        <h2 style="font-size:1.2rem; margin:0 0 12px;">📜 All Quizzes Played (<?= $quizzesAttended ?>)</h2>
        <div class="card" style="padding:0; overflow:hidden; margin-bottom:28px;">
            <?php if (empty($playedQuizzes)): ?>
                <div style="padding:24px; text-align:center;" class="muted">You haven't completed any quizzes yet.</div>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table class="table" style="width:100%; border-collapse:collapse; font-size:13px; margin:0;">
                        <thead>
                            <tr style="background:var(--surface-0); border-bottom:1px solid var(--il-border); text-align:left; font-size:11px; text-transform:uppercase; color:var(--il-muted);">
                                <th style="padding:10px 14px;">Quiz</th>
                                <th style="padding:10px 14px;">Course / Folder</th>
                                <th style="padding:10px 14px;">Score</th>
                                <th style="padding:10px 14px;">Date Played</th>
                                <th style="padding:10px 14px; text-align:right;">Report</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($playedQuizzes as $pq): ?>
                                <tr style="border-bottom:1px solid var(--il-border);">
                                    <td style="padding:10px 14px;"><strong><?= Helper::e($pq['title']) ?></strong></td>
                                    <td style="padding:10px 14px;" class="muted"><?= Helper::e(($pq['course_title'] ?: 'QuizWiz') . ($pq['folder_name'] ? ' / ' . $pq['folder_name'] : '')) ?></td>
                                    <td style="padding:10px 14px; font-weight:700;">
                                        <?php $pqSameDay = !empty($pq['course_id']) && !empty($pq['submitted_at']) && date('Y-m-d', strtotime($pq['submitted_at'])) >= date('Y-m-d'); ?>
                                        <?= $pqSameDay ? '⏳ Tomorrow' : ($pq['score_obtained'] !== null ? ((float)$pq['score_obtained'] . ' / ' . (float)$pq['total_marks']) : 'Pending') ?>
                                    </td>
                                    <td style="padding:10px 14px;" class="muted"><?= $pq['submitted_at'] ? date('d M Y, h:i A', strtotime($pq['submitted_at'])) : '—' ?></td>
                                    <td style="padding:10px 14px; text-align:right;">
                                        <?php if ($pqSameDay): ?>
                                            <span class="muted" style="font-size:12px;">Tomorrow</span>
                                        <?php else: ?>
                                            <a href="/student/performance?assessment_id=<?= (int)$pq['assessment_id'] ?>" class="btn btn-xs btn-outline-primary">View Report →</a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- FREE QUIZ SECTION -->
        <div class="card" style="padding:22px; background:linear-gradient(135deg,#1E1B4B,#312E81); color:#fff;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px;">
                <div>
                    <span class="badge" style="background:#FF7A18; color:#fff; margin-bottom:6px;">FREE QUIZ</span>
                    <h3 style="margin:0; color:#fff;">Today's Free Daily Quiz &amp; Brain Gym</h3>
                    <p style="margin:4px 0 0; color:#C7D2FE; font-size:13.5px;">Practice daily with 45-second timed questions and lateral thinking puzzles.</p>
                </div>
                <div style="display:flex; gap:10px;">
                    <a href="/quizwiz/daily-quiz" class="btn btn-primary">Play Free Quiz →</a>
                    <a href="/quizwiz/puzzles" class="btn" style="background:rgba(255,255,255,0.14); color:#fff; border:1px solid rgba(255,255,255,0.35);">Brain Puzzles</a>
                </div>
            </div>
        </div>
    </div>
</section>
<script>
(function() {
    const els = document.querySelectorAll('.qw-live-countdown');
    if (!els.length) return;
    function tick() {
        const now = Math.floor(Date.now() / 1000);
        els.forEach(el => {
            const diff = parseInt(el.dataset.liveTs || '0', 10) - now;
            if (diff <= 0) {
                if (!el.dataset.unlocking) {
                    el.dataset.unlocking = '1';
                    setTimeout(() => {
                        const a = document.createElement('a');
                        a.href = '/student/assessment/take?id=' + encodeURIComponent(el.dataset.quizId);
                        a.className = 'btn btn-xs btn-primary';
                        a.textContent = 'Start →';
                        el.replaceWith(a);
                    }, Math.floor(Math.random() * 2500));
                }
            } else {
                const d = Math.floor(diff / 86400);
                const h = Math.floor((diff % 86400) / 3600);
                const m = Math.floor((diff % 3600) / 60);
                const s = diff % 60;
                const pad = n => String(n).padStart(2, '0');
                el.textContent = '🔒 ' + (d > 0 ? d + 'd ' : '') + pad(h) + ':' + pad(m) + ':' + pad(s);
            }
        });
    }
    tick();
    setInterval(tick, 1000);
})();
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>
