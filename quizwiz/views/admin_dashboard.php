<?php
use App\Aiverse;
use App\Auth;
use App\Database;
use App\Helper;
use App\Session;

$db = Database::connect();
Aiverse::ensureSchema();
\App\FeeManagement::ensureTable();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'review_slot_request') {
    if (Session::verifyCsrf($_POST['csrf'] ?? null)) {
        try {
            $reqId = (int)($_POST['request_id'] ?? 0);
            $decision = (string)($_POST['decision'] ?? '');
            $updatedSlot = Aiverse::reviewSlotChangeRequest($reqId, $decision, (int)Auth::id());
            Session::flash('success', $decision === 'approved'
                ? '✓ Slot change approved (' . $updatedSlot . ').'
                : 'Slot change request rejected.');
        } catch (\Throwable $e) {
            Session::flash('error', $e->getMessage());
        }
    } else {
        Session::flash('error', 'Security token expired.');
    }
    Helper::redirect('/school');
}

$slotRequests = $db->prepare("
    SELECT r.*, COALESCE(s.full_name, u.email) AS student_name, u.email, c.title AS course_title
    FROM aiverse_slot_requests r
    JOIN aiverse_courses c ON c.id = r.course_id
    JOIN users u ON u.id = r.student_user_id
    LEFT JOIN students s ON s.user_id = u.id
    WHERE c.school_id = ? AND r.status = 'pending'
    ORDER BY r.created_at ASC
");
$slotRequests->execute([$schoolId]);
$pendingSlotRequests = $slotRequests->fetchAll();

$flashSuccess = Session::flash('success');
$flashError   = Session::flash('error');

$totalStudents = (int)$db->query("SELECT COUNT(*) FROM users WHERE school_id = " . (int)$schoolId . " AND role = 'student'")->fetchColumn();
$totalCourses  = (int)$db->query("SELECT COUNT(*) FROM aiverse_courses WHERE school_id = " . (int)$schoolId . " AND status = 'published'")->fetchColumn();

$summaryStmt = $db->prepare("
    SELECT COUNT(*) AS total_purchases,
           COALESCE(SUM(COALESCE(sf.amount_paid, c.fee)), 0) AS total_revenue
    FROM aiverse_enrollments ae
    JOIN aiverse_courses c ON c.id = ae.course_id
    LEFT JOIN student_fees sf ON sf.id = ae.fee_id
    WHERE c.school_id = ? AND ae.status != 'cancelled'
");
$summaryStmt->execute([$schoolId]);
$summary = $summaryStmt->fetch() ?: ['total_purchases' => 0, 'total_revenue' => 0];

// 1. Purchases per course
$courseStmt = $db->prepare("
    SELECT c.title, COUNT(ae.id) AS bought_count
    FROM aiverse_courses c
    LEFT JOIN aiverse_enrollments ae ON ae.course_id = c.id AND ae.status != 'cancelled'
    WHERE c.school_id = ?
    GROUP BY c.id, c.title
    ORDER BY bought_count DESC, c.id DESC
    LIMIT 12
");
$courseStmt->execute([$schoolId]);
$courseRows = $courseStmt->fetchAll();
$courseLabels = array_map(fn($r) => (string)$r['title'], $courseRows);
$courseCounts = array_map(fn($r) => (int)$r['bought_count'], $courseRows);

// 2. Daily purchases (last 14 days)
$dailyStmt = $db->prepare("
    SELECT DATE(ae.created_at) AS d, COUNT(*) AS cnt
    FROM aiverse_enrollments ae
    JOIN aiverse_courses c ON c.id = ae.course_id
    WHERE c.school_id = ? AND ae.status != 'cancelled' AND ae.created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
    GROUP BY DATE(ae.created_at)
    ORDER BY d ASC
");
$dailyStmt->execute([$schoolId]);
$dailyMap = [];
foreach ($dailyStmt->fetchAll() as $dr) {
    $dailyMap[(string)$dr['d']] = (int)$dr['cnt'];
}
$dailyLabels = [];
$dailyCounts = [];
for ($i = 13; $i >= 0; $i--) {
    $dKey = date('Y-m-d', strtotime("-{$i} days"));
    $dailyLabels[] = date('d M', strtotime($dKey));
    $dailyCounts[] = $dailyMap[$dKey] ?? 0;
}

// 3. Purchases by time slot
$slotMap = array_fill_keys(Aiverse::TIME_SLOTS, 0);
$slotStmt = $db->prepare("
    SELECT ae.batch_slot
    FROM aiverse_enrollments ae
    JOIN aiverse_courses c ON c.id = ae.course_id
    WHERE c.school_id = ? AND ae.status != 'cancelled' AND ae.batch_slot IS NOT NULL
");
$slotStmt->execute([$schoolId]);
foreach ($slotStmt->fetchAll(\PDO::FETCH_COLUMN) as $bs) {
    foreach (Aiverse::TIME_SLOTS as $sl) {
        if (str_starts_with((string)$bs, $sl)) {
            $slotMap[$sl]++;
            break;
        }
    }
}
$slotLabels = array_map(fn($s) => explode(' – ', $s)[0], array_keys($slotMap));
$slotCounts = array_values($slotMap);

// 4. Recent purchases
$recentStmt = $db->prepare("
    SELECT ae.student_user_id, COALESCE(s.full_name, u.email) AS student_name, u.email, c.title AS course_title,
           ae.batch_slot, COALESCE(sf.amount_paid, c.fee) AS amount_paid, ae.created_at
    FROM aiverse_enrollments ae
    JOIN aiverse_courses c ON c.id = ae.course_id
    JOIN users u ON u.id = ae.student_user_id
    LEFT JOIN students s ON s.user_id = u.id
    LEFT JOIN student_fees sf ON sf.id = ae.fee_id
    WHERE c.school_id = ? AND ae.status != 'cancelled'
    ORDER BY ae.created_at DESC
    LIMIT 15
");
$recentStmt->execute([$schoolId]);
$recentPurchases = $recentStmt->fetchAll();

// 5. Recent Quiz Results & Attempts
$recentResults = [];
try {
    \App\AcademicAssessment::ensureTable();
    $resStmt = $db->prepare("
        SELECT sub.student_user_id, sub.assessment_id, sub.score_obtained, sub.status, sub.submitted_at,
               COALESCE(NULLIF(s.full_name, ''), u.email) AS student_name, u.email,
               aa.title AS quiz_title, aa.total_marks, COALESCE(c.title, 'General') AS course_title
        FROM assessment_submissions sub
        JOIN academic_assessments aa ON aa.id = sub.assessment_id
        LEFT JOIN aiverse_courses c ON c.id = aa.course_id
        JOIN users u ON u.id = sub.student_user_id
        LEFT JOIN students s ON s.user_id = u.id
        WHERE (aa.school_id = ? OR c.school_id = ?) AND sub.status IN ('submitted', 'evaluated', 'late')
        ORDER BY COALESCE(sub.submitted_at, sub.started_at) DESC, sub.id DESC
        LIMIT 25
    ");
    $resStmt->execute([$schoolId, $schoolId]);
    $recentResults = $resStmt->fetchAll();
} catch (\Throwable $e) {}

\App\SeasonBadges::syncPastSeasonRankBadges($schoolId);
$adminSeasonTop3 = \App\SeasonBadges::getSeasonLeaderboard($schoolId, (int)date('Y'), false);
$adminSeasonTop3 = array_slice($adminSeasonTop3, 0, 3);

$pageTitle = 'QuizWiz Admin — Sales & Enrollments';
require \App\Helper::view('layouts/header.php');
?>
<div class="admin-shell">
    <?php require \App\Helper::view('school/_sidebar.php'); ?>
    <div>
        <div class="dashboard-header" style="align-items:center;">
            <div>
                <span class="kicker">🏆 QUIZWIZ ADMIN</span>
                <h1 style="margin-top:2px;">Course Purchases &amp; Analytics</h1>
                <p class="muted" style="margin-top:4px;">Live enrollment counts, revenue, and 6 AM – 11 PM time-slot distribution.</p>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="/school/courses" class="btn btn-sm btn-primary">📚 Manage Courses</a>
                <a href="/school/results" class="btn btn-sm btn-outline-primary">🏆 Results</a>
                <a href="/school/student-performance" class="btn btn-sm btn-outline-primary">📊 Student Reports</a>
            </div>
        </div>

        <?php if (!empty($flashSuccess)): ?>
            <div class="alert alert-success" style="margin-bottom:14px;"><?= Helper::e($flashSuccess) ?></div>
        <?php endif; ?>
        <?php if (!empty($flashError)): ?>
            <div class="alert alert-error" style="margin-bottom:14px;"><?= Helper::e($flashError) ?></div>
        <?php endif; ?>

        <?php if (!empty($pendingSlotRequests)): ?>
            <div class="card" style="padding:18px; margin-bottom:20px; border-left:4px solid #F59E0B;">
                <h3 style="margin:0 0 12px;">🕒 Pending Time-Slot Change Requests (<?= count($pendingSlotRequests) ?>)</h3>
                <div style="overflow-x:auto;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Course</th>
                                <th>Current → Requested</th>
                                <th>Availability</th>
                                <th>Reason</th>
                                <th style="text-align:right;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $countsByCourse = []; ?>
                            <?php foreach ($pendingSlotRequests as $sr): ?>
                                <?php
                                    $reqCid = (int)$sr['course_id'];
                                    $reqCounts = $countsByCourse[$reqCid] ??= Aiverse::slotCountsForCourse($reqCid);
                                    $reqUsed = (int)($reqCounts[$sr['requested_slot']] ?? 0);
                                    $reqAvail = $reqUsed < 50;
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= Helper::e($sr['student_name']) ?></strong>
                                        <div class="muted" style="font-size:11.5px;"><?= Helper::e($sr['email']) ?></div>
                                    </td>
                                    <td><?= Helper::e($sr['course_title']) ?></td>
                                    <td>
                                        <span class="muted" style="font-size:12px;"><?= Helper::e(explode(' (Batch', (string)($sr['current_slot'] ?: 'None'))[0]) ?></span>
                                        → <strong><?= Helper::e($sr['requested_slot']) ?></strong>
                                    </td>
                                    <td>
                                        <span class="badge <?= $reqAvail ? 'badge-success' : 'badge-danger' ?>"><?= $reqUsed ?>/50 <?= $reqAvail ? 'Available' : 'Full' ?></span>
                                    </td>
                                    <td class="muted" style="font-size:12px;"><?= Helper::e($sr['reason'] ?: '—') ?></td>
                                    <td style="text-align:right; white-space:nowrap;">
                                        <form method="post" action="/school" style="display:inline-flex; gap:6px; margin:0;">
                                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                            <input type="hidden" name="action" value="review_slot_request">
                                            <input type="hidden" name="request_id" value="<?= (int)$sr['id'] ?>">
                                            <button type="submit" name="decision" value="approved" class="btn btn-xs btn-success"<?= !$reqAvail ? ' disabled' : '' ?>>✓ Approve</button>
                                            <button type="submit" name="decision" value="rejected" class="btn btn-xs btn-outline-danger">✕ Reject</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

        <div class="grid grid-4">
            <div class="stat"><span class="ico">🛒</span><span class="n"><?= (int)$summary['total_purchases'] ?></span><span class="l">Total Purchases</span></div>
            <div class="stat" style="border-left-color:#16A34A"><span class="ico">💰</span><span class="n">₹<?= number_format((float)$summary['total_revenue'], 0) ?></span><span class="l">Total Revenue</span></div>
            <div class="stat" style="border-left-color:#2563EB"><span class="ico">👩‍🎓</span><span class="n"><?= $totalStudents ?></span><span class="l">Registered Students</span></div>
            <div class="stat" style="border-left-color:#7C2D5C"><span class="ico">📚</span><span class="n"><?= $totalCourses ?></span><span class="l">Published Courses</span></div>
        </div>

        <div class="grid grid-2 mt-3">
            <div class="chart-card">
                <h3>📊 Students Bought per Course</h3>
                <p class="chart-sub">Total active enrollments by course.</p>
                <div class="chart-wrap">
                    <canvas id="qw-chart-courses"></canvas>
                </div>
            </div>
            <div class="chart-card">
                <h3>📈 Daily Purchases (Last 14 Days)</h3>
                <p class="chart-sub">New enrollments per day.</p>
                <div class="chart-wrap">
                    <canvas id="qw-chart-daily"></canvas>
                </div>
            </div>
        </div>

        <div class="chart-card mt-3">
            <h3>🕒 Students by Time Slot (6 AM – 11 PM)</h3>
            <p class="chart-sub">Distribution of enrolled students across hourly slots (50 max per batch).</p>
            <div class="chart-wrap" style="height:240px;">
                <canvas id="qw-chart-slots"></canvas>
            </div>
        </div>

        <div class="card mt-3" style="padding:18px;">
            <h3 style="margin:0 0 12px;">🧾 Recent Course Purchases</h3>
            <?php if (empty($recentPurchases)): ?>
                <p class="muted" style="margin:0;">No course purchases yet.</p>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Course</th>
                                <th>Time Slot</th>
                                <th>Amount</th>
                                <th>Purchased</th>
                                <th style="text-align:right;">Report</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentPurchases as $rp): ?>
                                <tr>
                                    <td>
                                        <strong><?= Helper::e($rp['student_name']) ?></strong>
                                        <div class="muted" style="font-size:11.5px;"><?= Helper::e($rp['email']) ?></div>
                                    </td>
                                    <td><?= Helper::e($rp['course_title']) ?></td>
                                    <td><span class="badge" style="background:#EEF2FF; color:#3730A3;"><?= Helper::e(explode(' (Batch', (string)($rp['batch_slot'] ?: 'Not set'))[0]) ?></span></td>
                                    <td><strong><?= (float)$rp['amount_paid'] > 0 ? '₹' . number_format((float)$rp['amount_paid'], 2) : 'FREE' ?></strong></td>
                                    <td class="muted" style="font-size:12px;"><?= date('d M Y, h:i A', strtotime((string)$rp['created_at'])) ?></td>
                                    <td style="text-align:right;">
                                        <a href="/school/student-performance?student_id=<?= (int)$rp['student_user_id'] ?>" class="btn btn-xs btn-outline-primary">📊 Report</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card mt-3" style="padding:18px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
                <h3 style="margin:0;">📝 Recent Quiz Results &amp; Attempts</h3>
                <a href="/school/results" class="btn btn-xs btn-outline-primary">View All Results →</a>
            </div>
            <?php if (empty($recentResults)): ?>
                <p class="muted" style="margin:0;">No quiz submissions recorded yet.</p>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Quiz</th>
                                <th>Course</th>
                                <th>Score</th>
                                <th>Submitted</th>
                                <th style="text-align:right;">Details</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentResults as $rr): ?>
                                <?php
                                    $maxM = (float)($rr['total_marks'] ?: 0);
                                    $gotM = $rr['score_obtained'] !== null ? (float)$rr['score_obtained'] : null;
                                    $pctR = ($gotM !== null && $maxM > 0) ? round(($gotM / $maxM) * 100, 1) : null;
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= Helper::e($rr['student_name']) ?></strong>
                                        <div class="muted" style="font-size:11.5px;"><?= Helper::e($rr['email']) ?></div>
                                    </td>
                                    <td><strong><?= Helper::e($rr['quiz_title']) ?></strong></td>
                                    <td><?= Helper::e($rr['course_title']) ?></td>
                                    <td>
                                        <?php if ($gotM !== null): ?>
                                            <strong><?= $gotM ?> / <?= $maxM ?></strong>
                                            <?php if ($pctR !== null): ?> <span class="muted" style="font-size:12px;">(<?= $pctR ?>%)</span><?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge badge-info">Pending</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="muted" style="font-size:12px;"><?= !empty($rr['submitted_at']) ? date('d M Y, h:i A', strtotime((string)$rr['submitted_at'])) : '—' ?></td>
                                    <td style="text-align:right;">
                                        <a href="/school/student-performance?student_id=<?= (int)$rr['student_user_id'] ?>&amp;assessment_id=<?= (int)$rr['assessment_id'] ?>" class="btn btn-xs btn-outline-primary">📊 Answers &amp; Report</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card mt-3" style="padding:18px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
                <div>
                    <h3 style="margin:0;">🏅 All Season &amp; Achievement Badges</h3>
                    <p class="muted" style="margin:2px 0 0; font-size:12.5px;">Rank 1: Diamond · Rank 2: Ruby · Rank 3: Emerald (awarded with season year), plus Quiz &amp; Points badges.</p>
                </div>
                <a href="/school/students?status=active" class="btn btn-xs btn-outline-primary">View All Students &amp; Schools →</a>
            </div>
            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(200px, 1fr)); gap:10px; margin-bottom:14px;">
                <?php foreach ([1 => 'Diamond · Rank 1', 2 => 'Ruby · Rank 2', 3 => 'Emerald · Rank 3'] as $rk => $rkLabel): ?>
                    <div style="display:flex; align-items:center; gap:10px; padding:10px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:10px;">
                        <?= \App\SeasonBadges::renderBadgeSvg('rank_' . $rk, (int)date('Y'), 46) ?>
                        <div>
                            <div style="font-weight:800; font-size:13px;"><?= $rkLabel ?></div>
                            <div class="muted" style="font-size:11.5px;">
                                <?php if (!empty($adminSeasonTop3[$rk - 1])): ?>
                                    Leader: <strong><?= Helper::e($adminSeasonTop3[$rk - 1]['student_name']) ?></strong> (<?= (float)$adminSeasonTop3[$rk - 1]['total_points'] ?> pts)
                                <?php else: ?>
                                    Awarded at season end
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php foreach (\App\SeasonBadges::MILESTONES as $mk => $mm): ?>
                    <div style="display:flex; align-items:center; gap:10px; padding:10px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:10px;">
                        <?= \App\SeasonBadges::renderBadgeSvg($mk, null, 42) ?>
                        <div>
                            <div style="font-weight:800; font-size:12.5px;"><?= Helper::e($mm['title']) ?></div>
                            <div class="muted" style="font-size:11px;"><?= Helper::e($mm['desc']) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
(function () {
    if (typeof Chart === 'undefined') return;
    new Chart(document.getElementById('qw-chart-courses'), {
        type: 'bar',
        data: {
            labels: <?= json_encode($courseLabels) ?>,
            datasets: [{ label: 'Students Bought', data: <?= json_encode($courseCounts) ?>, backgroundColor: '#FF7A18', borderRadius: 6 }]
        },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
    });
    new Chart(document.getElementById('qw-chart-daily'), {
        type: 'line',
        data: {
            labels: <?= json_encode($dailyLabels) ?>,
            datasets: [{ label: 'Purchases', data: <?= json_encode($dailyCounts) ?>, borderColor: '#2563EB', backgroundColor: 'rgba(37,99,235,0.14)', fill: true, tension: 0.3 }]
        },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
    });
    new Chart(document.getElementById('qw-chart-slots'), {
        type: 'bar',
        data: {
            labels: <?= json_encode($slotLabels) ?>,
            datasets: [{ label: 'Students', data: <?= json_encode($slotCounts) ?>, backgroundColor: '#16A34A', borderRadius: 4 }]
        },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
    });
})();
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>
