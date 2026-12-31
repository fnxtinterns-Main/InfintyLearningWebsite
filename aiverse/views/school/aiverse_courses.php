<?php
declare(strict_types=1);

use App\Auth;
use App\Aiverse;
use App\Helper;
use App\School;
use App\Session;
use App\Database;

Auth::requireRole('admin', 'teacher');
$user = Auth::user();
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : 0;
if (($user['role'] ?? '') === 'teacher' && !School::isMathAI($schoolId)) {
    http_response_code(403);
    die('Access denied.');
}
$school = $schoolId ? School::find($schoolId) : null;
$isQuizWiz = School::isQuizWiz($schoolId);
$isMathAI = School::isMathAI($schoolId);

$allCourses = Aiverse::getCourses('all', ($isQuizWiz || $isMathAI) ? $schoolId : 0);
$chaptersByCourse = [];
$schoolAssessments = [];
$aiqcParent = null;
$aiqcChildren = [];
$aiqcCourses = [];
$aiqcPromo = null;
$aiqcPurchaseStats = [];
try {
    $cDb = Database::connect();
    if ($isQuizWiz || !$isMathAI) {
        $aiqcHier = \App\AiqcCourseManager::ensureHierarchy($cDb);
        $aiqcParent = $aiqcHier['parent'] ?? null;
        $aiqcChildren = $aiqcHier['children'] ?? [];
        if ($aiqcParent) {
            $aiqcCourses = array_merge([$aiqcParent], $aiqcChildren);
        }
        $aiqcPromo = \App\AiqcCourseManager::getPromoStatus($cDb);
        $psRows = $cDb->query("
            SELECT course_id,
                   COUNT(*) AS total_cnt,
                   SUM(verification_status IN ('verified','auto_verified') AND payment_status = 'paid') AS verified_cnt,
                   SUM(verification_status = 'pending_verification') AS pending_cnt
            FROM course_purchases
            GROUP BY course_id
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($psRows as $psr) {
            $aiqcPurchaseStats[(int)$psr['course_id']] = $psr;
        }
    }
    foreach (array_merge($allCourses, $aiqcCourses) as $ac) {
        $chaptersByCourse[(int)$ac['id']] = Aiverse::getCourseChapters((int)$ac['id']);
    }
    $aStmt = $cDb->prepare("SELECT id, title FROM academic_assessments WHERE school_id = ? AND status = 'published' ORDER BY id DESC LIMIT 100");
    $aStmt->execute([$schoolId]);
    $schoolAssessments = $aStmt->fetchAll();
} catch (\Throwable $e) {}
$allEnrollments = Aiverse::getAllEnrollments();

// Group enrollments by course_id
$scholarsByCourse = [];
$enrollCounts = [];
foreach ($allEnrollments as $en) {
    $cid = (int)$en['course_id'];
    if (!isset($scholarsByCourse[$cid])) {
        $scholarsByCourse[$cid] = [];
    }
    $scholarsByCourse[$cid][] = [
        'student_user_id' => (int)$en['student_user_id'],
        'student_name'    => $en['student_name'] ?: 'Scholar #' . $en['student_user_id'],
        'student_email'   => $en['student_email'] ?? '',
        'student_phone'   => $en['student_phone'] ?? '',
        'city'            => $en['city'] ?? '',
        'district'        => $en['district'] ?? '',
        'state'           => $en['state'] ?? '',
        'amount_due'      => (float)($en['amount_due'] ?? $en['course_fee']),
        'amount_paid'     => (float)($en['amount_paid'] ?? 0),
        'payment_status'  => $en['payment_status'] ?? 'pending',
        'enrolled_at'     => date('d M Y', strtotime($en['created_at'])),
    ];
}

foreach (array_merge($allCourses, $aiqcCourses) as $c) {
    $cid = (int)$c['id'];
    $enrollCounts[$cid] = count($scholarsByCourse[$cid] ?? []);
}

$pageTitle = 'Manage AI Courses — ' . ($school['name'] ?? 'AIVERSE');
require \App\Helper::view('layouts/header.php');
?>
<div class="admin-shell">
    <?php require \App\Helper::view('school/_sidebar.php'); ?>
    <div style="min-width:0; width:100%;">
        <!-- AIVERSE ADMIN SUB-NAVIGATION TABS -->
        <div style="display:flex; gap:8px; border-bottom:1.5px solid var(--il-border); margin-bottom:20px; padding-bottom:10px; overflow-x:auto;">
            <a href="/school/courses" class="btn btn-sm btn-primary" style="border-radius:999px; font-weight:700;">🤖 AI Courses &amp; Curriculum</a>
            <a href="/school/bundles" class="btn btn-sm btn-outline-secondary" style="border-radius:999px; font-weight:700;">📦 Course Bundles &amp; Discounts</a>
            <a href="/school/banners" class="btn btn-sm btn-outline-secondary" style="border-radius:999px; font-weight:700;">📢 Promo Banners</a>
        </div>

        <div class="dashboard-header" style="flex-wrap:wrap; gap:16px;">
            <div>
                <span class="kicker"><?= $isMathAI ? '📐 mathAI ACADEMY' : ($isQuizWiz ? '⚡ QUIZWIZ STORE' : '🤖 AIVERSE CURRICULUM') ?></span>
                <h1 style="margin:2px 0 0;"><?= $isMathAI ? 'mathAI Courses &amp; Chapter Tickets' : ($isQuizWiz ? 'QuizWiz Courses &amp; Test Series' : 'AI Courses &amp; Curriculum') ?></h1>
                <p class="muted"><?= $isMathAI ? 'Create courses, sell individual chapter tickets via Razorpay, and attach class revision tests.' : ($isQuizWiz ? 'Create store courses with GST, active dates, starred dashboard order, and multi-file quiz folders.' : 'Publish new AI programs, edit course modules, configure fees, and manage enrolled scholars.') ?></p>
            </div>
            <button type="button" class="btn btn-primary" onclick="openCourseModal(null)"><?= ($isQuizWiz || $isMathAI) ? '+ Add New Course' : '+ Publish New AI Course' ?></button>
        </div>

        <?php if ($msg = Session::flash('success')): ?>
            <div class="alert alert-success" style="margin-bottom:20px; font-weight:600; font-size:14px; border-radius:10px;">
                <?= Helper::e($msg) ?>
            </div>
        <?php endif; ?>

        <?php if ($msg = Session::flash('info')): ?>
            <div class="alert alert-info" style="margin-bottom:20px; font-weight:600; font-size:14px; border-radius:10px;">
                <?= Helper::e($msg) ?>
            </div>
        <?php endif; ?>

        <?php if ($msg = Session::flash('error')): ?>
            <div class="alert alert-danger" style="margin-bottom:20px; font-weight:600; font-size:14px; border-radius:10px;">
                <?= Helper::e($msg) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($aiqcCourses)): ?>
        <!-- ALL INDIA QUIZ CHAMPIONSHIP 2027 (13 COURSES: 1 ANNUAL PARENT + 12 MONTHLY CHALLENGERS) -->
        <div id="aiqc-courses-admin" class="card" style="border:1.5px solid #D97706; border-radius:1rem; overflow:hidden; padding:0; margin-bottom:1.75rem;">
            <div style="padding:1rem 1.25rem; border-bottom:1px solid var(--il-border); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; background:linear-gradient(90deg, rgba(254,243,199,0.45) 0%, transparent 100%);">
                <div>
                    <div style="font-size:11px; font-weight:800; color:#B45309; text-transform:uppercase; letter-spacing:0.06em;">🏆 Championship Hierarchy (1 Annual Parent + 12 Monthly Challengers)</div>
                    <h3 style="margin:2px 0 0; font-size:1.15rem;">ALL INDIA QUIZ CHAMPIONSHIP 2027</h3>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                    <span class="badge badge-warning"><?= count($aiqcCourses) ?> AIQC Courses</span>
                    <?php if ($aiqcPromo): ?>
                        <span class="badge badge-info">Intro Slots: <?= (int)$aiqcPromo['consumed_intro_count'] ?> / <?= (int)$aiqcPromo['promo_limit'] ?></span>
                    <?php endif; ?>
                    <a href="/admin/course-purchases#course-banners" class="btn btn-xs btn-outline-primary" style="font-size:11px; padding:4px 10px; font-weight:700;">🖼️ Manage Banners</a>
                    <a href="/admin/course-purchases" class="btn btn-xs btn-outline-secondary" style="font-size:11px; padding:4px 10px; font-weight:700;">💳 Purchases &amp; Pricing</a>
                </div>
            </div>

            <div style="overflow-x:auto; width:100%; -webkit-overflow-scrolling:touch;">
                <table class="table" style="width:100%; border-collapse:collapse; font-size:0.8125rem; margin:0;">
                    <thead>
                        <tr style="background:var(--surface-0); border-bottom:1px solid var(--il-border); text-align:left; font-size:0.6875rem; text-transform:uppercase; color:var(--il-muted);">
                            <th style="padding:12px 14px;">Course &amp; Banner</th>
                            <th style="padding:12px 14px;">Type</th>
                            <th style="padding:12px 14px;">Price &amp; GST</th>
                            <th style="padding:12px 14px;">Active Dates</th>
                            <th style="padding:12px 14px;">Enrolled</th>
                            <th style="padding:12px 14px;">Purchases</th>
                            <th style="padding:12px 14px;">Status</th>
                            <th style="padding:12px 14px; text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($aiqcCourses as $ac):
                            $acid = (int)$ac['id'];
                            $isParent = (($ac['course_kind'] ?? '') === 'aiqc_annual');
                            $acFee = (float)($ac['fee'] ?? 0);
                            $acTotal = Aiverse::effectiveFee($ac);
                            $acEnrolled = (int)($enrollCounts[$acid] ?? 0);
                            $pStat = $aiqcPurchaseStats[$acid] ?? ['total_cnt' => 0, 'verified_cnt' => 0, 'pending_cnt' => 0];
                            $acStatus = (string)($ac['status'] ?? 'published');
                            $acBadge = $acStatus === 'published' ? 'success' : ($acStatus === 'archived' ? 'danger' : 'warning');
                            $acLabel = $acStatus === 'published' ? 'ACTIVE' : ($acStatus === 'archived' ? 'DEACTIVATED' : 'DRAFT');
                        ?>
                        <tr style="border-bottom:1px solid var(--il-border);<?= $isParent ? ' background:rgba(254,243,199,0.22); border-left:4px solid #D97706;' : '' ?>">
                            <td style="padding:12px 14px;">
                                <div style="display:flex; align-items:center; gap:10px; min-width:210px;">
                                    <img src="<?= Helper::e(\App\AiqcCourseManager::getCourseBannerUrl($acid)) ?>&amp;v=<?= md5((string)($ac['banner_storage_path'] ?? $ac['thumbnail_url'] ?? 'def')) ?>" alt="<?= Helper::e((string)$ac['title']) ?>" loading="lazy" style="width:68px; height:38px; object-fit:cover; border-radius:6px; flex-shrink:0; background:#0f172a; border:1px solid var(--il-border);">
                                    <div>
                                        <div style="font-weight:800; color:var(--il-text);"><?= Helper::e((string)$ac['title']) ?></div>
                                        <div class="muted" style="font-size:11px;"><?= Helper::e(mb_strimwidth((string)($ac['tagline'] ?: $ac['overview'] ?? ''), 0, 72, '...')) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td style="padding:12px 14px; white-space:nowrap;">
                                <?php if ($isParent): ?>
                                    <span class="badge badge-warning" style="font-size:10px;">PARENT · ANNUAL PACKAGE</span>
                                <?php else: ?>
                                    <span class="badge badge-info" style="font-size:10px;">MONTH <?= (int)$ac['aiqc_month_number'] ?> OF 12</span>
                                <?php endif; ?>
                            </td>
                            <td style="padding:12px 14px; white-space:nowrap;">
                                <strong>₹<?= number_format($acTotal, 2) ?></strong>
                                <div class="muted" style="font-size:10.5px;">₹<?= number_format($acFee, 0) ?> + 18% GST</div>
                            </td>
                            <td style="padding:12px 14px; white-space:nowrap; font-size:12px;">
                                <?= Helper::e((string)($ac['active_from'] ?: '—')) ?> → <?= Helper::e((string)($ac['active_until'] ?: '—')) ?>
                            </td>
                            <td style="padding:12px 14px; white-space:nowrap;">
                                <button type="button" class="btn btn-xs btn-outline-primary" style="font-size:11px; padding:3px 8px;" onclick="viewScholars(<?= $acid ?>, '<?= Helper::e(addslashes((string)$ac['title'])) ?>')">
                                    <?= $acEnrolled ?> Enrolled
                                </button>
                            </td>
                            <td style="padding:12px 14px; white-space:nowrap; font-size:11.5px;">
                                <a href="/admin/course-purchases?course_id=<?= $acid ?>" style="text-decoration:underline; font-weight:700;">
                                    <?= (int)$pStat['verified_cnt'] ?> verified · <?= (int)$pStat['pending_cnt'] ?> pending
                                </a>
                            </td>
                            <td style="padding:12px 14px; white-space:nowrap;">
                                <span class="badge badge-<?= $acBadge ?>" style="text-transform:uppercase; font-size:10px;"><?= $acLabel ?></span>
                            </td>
                            <td style="padding:12px 14px; text-align:right; white-space:nowrap;">
                                <div style="display:flex; justify-content:flex-end; gap:6px; align-items:center;">
                                    <a href="/admin/course-purchases#course-banners" class="btn btn-xs btn-outline-primary" style="font-size:11px; padding:3px 8px; font-weight:700;">🖼️ Banner</a>
                                    <button type="button" class="btn btn-xs btn-outline-primary" style="font-size:11px; padding:3px 8px; font-weight:700;" onclick="openCourseFolderModal(<?= $acid ?>, '<?= Helper::e(addslashes((string)$ac['title'])) ?>')">📂 Quizzes</button>
                                    <button type="button" class="btn btn-xs btn-secondary" style="font-size:11px; padding:3px 8px;" onclick="openCourseModal(<?= htmlspecialchars(json_encode($ac), ENT_QUOTES, 'UTF-8') ?>)">✏️ Edit</button>
                                    <form method="POST" action="/school/courses/save" style="display:inline; margin:0;">
                                        <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                        <input type="hidden" name="course_id" value="<?= $acid ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <button type="submit" class="btn btn-xs btn-outline-secondary" style="font-size:11px; padding:3px 8px;">
                                            <?= $acStatus === 'published' ? '⏸️ Deactivate' : '▶️ Activate' ?>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- COURSES LIST TABLE -->
        <div class="card" style="border:1px solid var(--il-border); border-radius:1rem; overflow:hidden; padding:0; margin-bottom:1.75rem;">
            <div style="padding:1rem 1.25rem; border-bottom:1px solid var(--il-border); display:flex; justify-content:space-between; align-items:center;">
                <h3 style="margin:0; font-size:1.15rem;">All Published &amp; Draft Courses</h3>
                <span class="badge badge-brand"><?= count($allCourses) ?> Total Tracks</span>
            </div>

            <div style="overflow-x:auto; width:100%; -webkit-overflow-scrolling:touch;">
                <table class="table" style="width:100%; border-collapse:collapse; font-size:0.8125rem; margin:0;">
                    <thead>
                        <tr style="background:var(--surface-0); border-bottom:1px solid var(--il-border); text-align:left; font-size:0.6875rem; text-transform:uppercase; color:var(--il-muted);">
                            <th style="padding:12px 14px;">Course Track</th>
                            <th style="padding:12px 14px;">Level</th>
                            <th style="padding:12px 14px;">Duration</th>
                            <th style="padding:12px 14px;">Fee</th>
                            <th style="padding:12px 14px;">Enrolled Scholars</th>
                            <th style="padding:12px 14px;">Status</th>
                            <th style="padding:12px 14px; text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($allCourses)): ?>
                            <tr>
                                <td colspan="7" style="text-align:center; padding:36px; color:var(--il-muted);">
                                    No courses found. Click "+ Publish New AI Course" to add one.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($allCourses as $c): ?>
                                <?php $count = $enrollCounts[(int)$c['id']] ?? 0; ?>
                                <tr style="border-bottom:1px solid var(--il-border);">
                                    <td style="padding:12px 14px; max-width:280px;">
                                        <strong><?= !empty($c['is_starred']) ? '⭐ ' : '' ?><?= Helper::e($c['title']) ?></strong>
                                        <?php if (!empty($c['badge'])): ?>
                                            <span class="badge badge-primary" style="font-size:9.5px; padding:2px 6px; margin-left:4px;"><?= Helper::e($c['badge']) ?></span>
                                        <?php endif; ?>
                                        <div class="muted" style="font-size:11.5px; margin-top:2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                                            <?= Helper::e($c['tagline'] ?: $c['overview']) ?>
                                        </div>
                                        <?php if (!empty($c['active_from']) || !empty($c['active_until'])): ?>
                                            <div class="muted" style="font-size:10.5px;">Active: <?= Helper::e($c['active_from'] ?: 'Now') ?> → <?= Helper::e($c['active_until'] ?: 'Always') ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding:12px 14px; white-space:nowrap;">
                                        <?= Helper::e($c['level'] ?? 'All Levels') ?>
                                    </td>
                                    <td style="padding:12px 14px; white-space:nowrap;">
                                        <?= Helper::e($c['duration'] ?? '8 Weeks') ?>
                                    </td>
                                    <td style="padding:12px 14px; font-family:'JetBrains Mono', monospace; font-weight:800; color:var(--il-primary); white-space:nowrap;">
                                        ₹<?= number_format(Aiverse::effectiveFee($c), 2) ?>
                                        <?php if (!empty($c['apply_gst'])): ?>
                                            <div class="muted" style="font-size:10px; font-weight:600;">₹<?= number_format((float)$c['fee'], 0) ?> + 18% GST</div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding:12px 14px; white-space:nowrap;">
                                        <?php if ($count > 0): ?>
                                            <button type="button" class="btn btn-xs btn-outline-primary" style="font-size:11px; font-weight:700; padding:3px 8px;" onclick="viewCourseScholars(<?= (int)$c['id'] ?>, '<?= Helper::e(addslashes($c['title'])) ?>')">
                                                👥 <?= $count ?> Scholar<?= $count === 1 ? '' : 's' ?> (Manage)
                                            </button>
                                        <?php else: ?>
                                            <span class="muted" style="font-size:11.5px;">0 Scholars</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding:12px 14px; white-space:nowrap;">
                                        <?php
                                            $stVal = (string)($c['status'] ?? 'published');
                                            $stBadge = $stVal === 'published' ? 'success' : ($stVal === 'archived' ? 'danger' : 'warning');
                                            $stLabel = $stVal === 'published' ? 'ACTIVE' : ($stVal === 'archived' ? 'DEACTIVATED' : 'DRAFT');
                                        ?>
                                        <span class="badge badge-<?= $stBadge ?>" style="text-transform:uppercase; font-size:10px;">
                                            <?= $stLabel ?>
                                        </span>
                                    </td>
                                    <td style="padding:12px 14px; text-align:right; white-space:nowrap;">
                                        <div style="display:flex; justify-content:flex-end; gap:6px; align-items:center;">
                                            <button type="button" class="btn btn-xs btn-outline-primary" style="font-size:11px; padding:3px 8px; font-weight:700;" onclick="openChaptersModal(<?= (int)$c['id'] ?>, '<?= Helper::e(addslashes($c['title'])) ?>')">
                                                🎫 Chapters
                                            </button>
                                            <button type="button" class="btn btn-xs btn-outline-primary" style="font-size:11px; padding:3px 8px; font-weight:700;" onclick="openCourseFolderModal(<?= (int)$c['id'] ?>, '<?= Helper::e(addslashes($c['title'])) ?>')">
                                                📂 Quizzes
                                            </button>
                                            <?php if ($isQuizWiz): ?>
                                                <button type="button" class="btn btn-xs btn-outline-primary" style="font-size:11px; padding:3px 8px; font-weight:700;" onclick="openShareModal(<?= (int)$c['id'] ?>, '<?= Helper::e(addslashes($c['title'])) ?>', '<?= Helper::e(addslashes($c['prize_info'] ?? '')) ?>')">
                                                    🔗 Share
                                                </button>
                                                <form method="POST" action="/school/courses/notify" style="display:inline; margin:0;">
                                                    <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                                    <input type="hidden" name="course_id" value="<?= (int)$c['id'] ?>">
                                                    <input type="hidden" name="action" value="notify_live">
                                                    <button type="submit" class="btn btn-xs btn-outline-secondary" style="font-size:11px; padding:3px 8px;" title="Notify enrolled players">🔔</button>
                                                </form>
                                                <?php
                                                    $podiumUnlockAt = 0;
                                                    try {
                                                        $lpStmt = \App\Database::connect()->prepare("
                                                            SELECT MAX(DATE(sub.submitted_at))
                                                            FROM assessment_submissions sub
                                                            JOIN academic_assessments aa ON aa.id = sub.assessment_id
                                                            WHERE aa.course_id = ? AND sub.status IN ('submitted','evaluated','late')
                                                        ");
                                                        $lpStmt->execute([(int)$c['id']]);
                                                        $lpDate = $lpStmt->fetchColumn();
                                                        if ($lpDate) {
                                                            $podiumUnlockAt = strtotime($lpDate . ' +1 day 09:00:00');
                                                        }
                                                        if (!empty($c['quiz_live_at'])) {
                                                            $liveNext = strtotime(date('Y-m-d', strtotime((string)$c['quiz_live_at'])) . ' +1 day 09:00:00');
                                                            $podiumUnlockAt = max($podiumUnlockAt, $liveNext);
                                                        }
                                                    } catch (\Throwable $e) {}
                                                    $podiumLocked = ($podiumUnlockAt > time());
                                                ?>
                                                <form method="POST" action="/school/courses/notify" style="display:inline; margin:0;" onsubmit="return <?= $podiumLocked ? 'false' : "confirm('Issue Top-3 & participation certificates for this course?')" ?>;">
                                                    <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                                    <input type="hidden" name="course_id" value="<?= (int)$c['id'] ?>">
                                                    <input type="hidden" name="action" value="award_top3">
                                                    <button type="submit" class="btn btn-xs btn-outline-secondary" style="font-size:11px; padding:3px 8px;<?= $podiumLocked ? ' opacity:0.55; cursor:not-allowed;' : '' ?>"<?= $podiumLocked ? ' disabled' : '' ?> title="<?= $podiumLocked ? ('🔒 Unlocks ' . date('d M, h:i A', $podiumUnlockAt) . ' (9 AM next day)') : 'Award Top 3 & Participant Certificates' ?>"><?= $podiumLocked ? '🔒 🏆' : '🏆' ?></button>
                                                </form>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-xs btn-secondary" style="font-size:11px; padding:3px 8px;" onclick="openCourseModal(<?= htmlspecialchars(json_encode($c), ENT_QUOTES, 'UTF-8') ?>)">
                                                ✏️ Edit
                                            </button>
                                            <form method="POST" action="/school/courses/save" style="display:inline; margin:0;">
                                                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                                <input type="hidden" name="course_id" value="<?= (int)$c['id'] ?>">
                                                <input type="hidden" name="action" value="toggle_status">
                                                <button type="submit" class="btn btn-xs btn-outline-secondary" style="font-size:11px; padding:3px 8px;" title="<?= $stVal === 'published' ? 'Deactivate (visible on store, cannot buy)' : 'Activate for purchase' ?>">
                                                    <?= $stVal === 'published' ? '⏸️ Deactivate' : '▶️ Activate' ?>
                                                </button>
                                            </form>
                                            <form method="POST" action="/school/courses/delete" style="display:inline; margin:0;" onsubmit="return confirm('Are you sure you want to delete <?= Helper::e(addslashes($c['title'])) ?>?');">
                                                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                                <input type="hidden" name="course_id" value="<?= (int)$c['id'] ?>">
                                                <button type="submit" class="btn btn-xs btn-outline-danger" style="font-size:11px; padding:3px 8px; color:#DC2626; border-color:#FECACA;" title="Delete Course">
                                                    🗑️
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</div>

<!-- MANAGE / REMOVE ENROLLED SCHOLARS MODAL -->
<div id="scholarsModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.65); z-index:99999; align-items:flex-start; justify-content:center; padding:80px 16px 24px; overflow:hidden; overscroll-behavior:contain; backdrop-filter:blur(4px);">
    <div style="background:#ffffff; border:1px solid var(--il-border); border-radius:18px; max-width:760px; width:100%; max-height:calc(100vh - 104px); overflow-y:auto; overscroll-behavior:contain; box-shadow:0 20px 40px rgba(0,0,0,0.25); position:relative; padding:28px;">
        
        <button type="button" onclick="closeScholarsModal()" style="position:absolute; top:20px; right:20px; background:var(--surface-2); border:none; width:34px; height:34px; border-radius:50%; font-size:18px; cursor:pointer; color:var(--il-text); display:flex; align-items:center; justify-content:center;">&times;</button>

        <span class="kicker" style="color:var(--il-primary); font-size:11px; font-weight:800; letter-spacing:0.04em;">ENROLLED SCHOLARS</span>
        <h2 id="scholarsModalTitle" style="font-size:1.45rem; margin:2px 0 16px;">Course Enrolled Scholars</h2>

        <div id="scholarsListContainer"></div>

        <div style="display:flex; justify-content:flex-end; margin-top:20px; border-top:1px solid var(--il-border); padding-top:14px;">
            <button type="button" class="btn btn-secondary" onclick="closeScholarsModal()">Close</button>
        </div>
    </div>
</div>

<!-- PUBLISH / EDIT COURSE MODAL -->
<div id="courseEditModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.65); z-index:99999; align-items:flex-start; justify-content:center; padding:80px 16px 24px; overflow:hidden; overscroll-behavior:contain; backdrop-filter:blur(4px);">
    <div style="background:#ffffff; border:1px solid var(--il-border); border-radius:18px; max-width:740px; width:100%; max-height:calc(100vh - 104px); overflow-y:auto; overscroll-behavior:contain; box-shadow:0 20px 40px rgba(0,0,0,0.25); position:relative; padding:28px;">
        
        <button type="button" onclick="closeCourseModal()" style="position:absolute; top:20px; right:20px; background:var(--surface-2); border:none; width:34px; height:34px; border-radius:50%; font-size:18px; cursor:pointer; color:var(--il-text); display:flex; align-items:center; justify-content:center;">&times;</button>

        <h2 id="modalHeading" style="font-size:1.45rem; margin:0 0 16px;">Publish New AI Course</h2>

        <form method="POST" action="/school/courses/save" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
            <input type="hidden" name="course_id" id="editCourseId" value="">

            <div class="grid grid-2" style="gap:16px; margin-bottom:14px;">
                <div>
                    <label class="label">Course Title *</label>
                    <input type="text" name="title" id="inpTitle" class="form-control" required placeholder="e.g. Generative AI &amp; LLM Engineering">
                </div>
                <div>
                    <label class="label">Course Slug / URL Identifier</label>
                    <input type="text" name="slug" id="inpSlug" class="form-control" placeholder="e.g. gen-ai-llm-engineering">
                </div>
            </div>

            <div style="margin-bottom:14px;">
                <label class="label">Short Tagline *</label>
                <input type="text" name="tagline" id="inpTagline" class="form-control" required placeholder="e.g. Master Prompt Engineering, LangChain, RAG architectures &amp; Vector DBs">
            </div>

            <div class="grid grid-3" style="gap:14px; margin-bottom:14px;">
                <div>
                    <label class="label">Category</label>
                    <input type="text" name="category" id="inpCategory" class="form-control" value="Artificial Intelligence">
                </div>
                <div>
                    <label class="label">Level</label>
                    <select name="level" id="inpLevel" class="form-control">
                        <option value="Complete Beginner">Complete Beginner</option>
                        <option value="Beginner to Intermediate" selected>Beginner to Intermediate</option>
                        <option value="Intermediate">Intermediate</option>
                        <option value="Intermediate to Advanced">Intermediate to Advanced</option>
                        <option value="Advanced">Advanced</option>
                        <option value="All Levels">All Levels</option>
                    </select>
                </div>
                <div>
                    <label class="label">Duration</label>
                    <input type="text" name="duration" id="inpDuration" class="form-control" placeholder="e.g. 8 Weeks · 32 Live Hours">
                </div>
            </div>

            <div class="grid grid-3" style="gap:14px; margin-bottom:14px;">
                <div>
                    <label class="label">Base Fee (₹) *</label>
                    <input type="number" step="0.01" name="fee" id="inpFee" class="form-control" required placeholder="4999.00" oninput="updateGstPreview()">
                    <label style="display:flex; align-items:center; gap:6px; margin-top:6px; font-size:12px; font-weight:600; cursor:pointer;">
                        <input type="checkbox" name="apply_gst" id="inpApplyGst" value="1" onchange="updateGstPreview()">
                        Add 18% GST (<span id="gstPreviewText">₹0.00</span>)
                    </label>
                </div>
                <div>
                    <label class="label">Active From</label>
                    <input type="date" name="active_from" id="inpActiveFrom" class="form-control">
                </div>
                <div>
                    <label class="label">Active Until</label>
                    <input type="date" name="active_until" id="inpActiveUntil" class="form-control">
                </div>
            </div>

            <?php if ($isQuizWiz): ?>
            <div class="grid grid-2" style="gap:14px; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:10px; padding:12px 14px; margin-bottom:14px;">
                <div>
                    <label class="label" style="color:#1E40AF; margin-bottom:4px;">🔒 Quiz Live Date &amp; Time (Paid Courses Only)</label>
                    <input type="datetime-local" name="quiz_live_at" id="inpQuizLiveAt" class="form-control">
                    <div class="muted" style="font-size:11.5px; margin-top:4px;">Leave empty to unlock immediately after purchase (Fee &gt; ₹0).</div>
                </div>
                <div>
                    <label class="label" style="color:#1E40AF; margin-bottom:4px;">🏆 Prize / Reward (Optional)</label>
                    <input type="text" name="prize_info" id="inpPrizeInfo" class="form-control" placeholder="e.g. 1st: ₹2,000 + Winner Certificate">
                    <div class="muted" style="font-size:11.5px; margin-top:4px;">Shown on store card and social share message.</div>
                </div>
            </div>
            <?php endif; ?>

            <div class="grid grid-3" style="gap:14px; margin-bottom:14px;">
                <div>
                    <label class="label">Badge Tag</label>
                    <input type="text" name="badge" id="inpBadge" class="form-control" placeholder="e.g. Featured Track, Popular">
                </div>
                <div>
                    <label class="label">Course Thumbnail</label>
                    <input type="file" name="thumbnail" accept="image/*" class="form-control" style="font-size:12px;">
                </div>
                <div>
                    <label class="label">Publish Status</label>
                    <select name="status" id="inpStatus" class="form-control">
                        <option value="published" selected>Published (Active — Visible &amp; Can Buy)</option>
                        <option value="archived">Deactivated (Visible on Store, Cannot Buy)</option>
                        <option value="draft">Draft (Hidden)</option>
                    </select>
                </div>
            </div>

            <div style="background:#FFFBEB; border:1px solid #FDE68A; border-radius:10px; padding:10px 14px; margin-bottom:14px;">
                <label style="display:flex; align-items:center; gap:8px; font-size:13px; font-weight:700; color:#92400E; cursor:pointer; margin:0;">
                    <input type="checkbox" name="is_starred" id="inpIsStarred" value="1">
                    ⭐ Star / Feature this course (Appears on Student Dashboard in FIFO order)
                </label>
            </div>

            <div style="margin-bottom:14px;">
                <label class="label">Course Overview / Description</label>
                <textarea name="overview" id="inpOverview" class="form-control" rows="3" placeholder="Explain what students will experience in this course..."></textarea>
            </div>

            <div style="margin-bottom:14px;">
                <label class="label">What This Course Provides (Key Outcomes - 1 per line)</label>
                <textarea name="outcomes" id="inpOutcomes" class="form-control" rows="4" placeholder="• Master prompt engineering and few-shot reasoning&#10;• Build production RAG pipelines&#10;• Deploy with FastAPI and Docker"></textarea>
            </div>

            <div style="margin-bottom:14px;">
                <label class="label">Curriculum / Modules Breakdown (1 per line)</label>
                <textarea name="curriculum" id="inpCurriculum" class="form-control" rows="4" placeholder="• Module 1: Foundations of Foundation Models&#10;• Module 2: Prompt Engineering &amp; JSON Outputs&#10;• Module 3: Vector Embeddings &amp; RAG&#10;• Module 4: Capstone Deployment"></textarea>
            </div>

            <div class="grid grid-2" style="gap:14px; margin-bottom:20px;">
                <div>
                    <label class="label">Prerequisites</label>
                    <input type="text" name="prerequisites" id="inpPrerequisites" class="form-control" placeholder="e.g. Basic Python knowledge">
                </div>
                <div>
                    <label class="label">What's Included</label>
                    <input type="text" name="includes" id="inpIncludes" class="form-control" placeholder="e.g. 32 Live Hours, Verified Certificate, Discord">
                </div>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px; border-top:1px solid var(--il-border); padding-top:16px;">
                <button type="button" class="btn btn-secondary" onclick="closeCourseModal()">Cancel</button>
                <button type="submit" class="btn btn-primary" id="btnSubmitCourse">Publish Course</button>
            </div>
        </form>

    </div>
</div>

<script>
var scholarsData = <?= json_encode($scholarsByCourse) ?>;

function viewCourseScholars(courseId, courseTitle) {
    document.getElementById('scholarsModalTitle').innerText = 'Scholars Enrolled in: ' + courseTitle;
    var list = scholarsData[courseId] || [];
    var container = document.getElementById('scholarsListContainer');

    if (list.length === 0) {
        container.innerHTML = '<div style="text-align:center; padding:30px; color:var(--il-muted);">No scholars currently enrolled in this track.</div>';
    } else {
        var html = `
            <table class="table" style="width:100%; border-collapse:collapse; font-size:13px;">
                <thead>
                    <tr style="border-bottom:2px solid var(--il-border); text-align:left; font-size:11px; text-transform:uppercase; color:var(--il-muted); background:var(--surface-0);">
                        <th style="padding:10px 12px;">Scholar Details</th>
                        <th style="padding:10px 12px;">Location</th>
                        <th style="padding:10px 12px;">Enrolled Date</th>
                        <th style="padding:10px 12px;">Payment Status</th>
                        <th style="padding:10px 12px; text-align:right;">Action</th>
                    </tr>
                </thead>
                <tbody>
        `;
        list.forEach(function(s) {
            var badgeClass = s.payment_status === 'paid' ? 'success' : (s.payment_status === 'partial' ? 'primary' : 'warning');
            html += `
                <tr style="border-bottom:1px solid var(--il-border);">
                    <td style="padding:12px 10px;">
                        <strong>${escapeHtml(s.student_name)}</strong>
                        <div class="muted" style="font-size:11.5px;">${escapeHtml(s.student_email)} · ${escapeHtml(s.student_phone)}</div>
                    </td>
                    <td style="padding:12px 10px;">
                        <div>${escapeHtml(s.city || '—')}</div>
                        <span class="muted" style="font-size:11.5px;">${escapeHtml(s.district || '')} ${escapeHtml(s.state ? ', ' + s.state : '')}</span>
                    </td>
                    <td style="padding:12px 10px;">${escapeHtml(s.enrolled_at)}</td>
                    <td style="padding:12px 10px;">
                        <span class="badge badge-${badgeClass}" style="text-transform:uppercase; font-size:10px;">${escapeHtml(s.payment_status)}</span>
                    </td>
                    <td style="padding:12px 10px; text-align:right;">
                        <form method="POST" action="/school/courses/unenroll" style="margin:0; display:inline;" onsubmit="return confirm('Remove scholar ${escapeHtml(s.student_name)} from this course? This will cancel their enrollment.');">
                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                            <input type="hidden" name="course_id" value="${courseId}">
                            <input type="hidden" name="student_user_id" value="${s.student_user_id}">
                            <input type="hidden" name="redirect_to" value="/school/courses">
                            <button type="submit" class="btn btn-xs btn-outline-danger" style="color:#DC2626; border-color:#FECACA; font-weight:700; font-size:11px; padding:4px 8px;">
                                Remove Scholar ✕
                            </button>
                        </form>
                    </td>
                </tr>
            `;
        });
        html += '</tbody></table>';
        container.innerHTML = html;
    }

    const sm = document.getElementById('scholarsModal');
    if (sm.parentElement !== document.body) document.body.appendChild(sm);
    sm.style.display = 'flex';
    document.body.style.overflow = 'hidden';
    document.documentElement.style.overflow = 'hidden';
}

function closeScholarsModal() {
    document.getElementById('scholarsModal').style.display = 'none';
    document.body.style.overflow = '';
    document.documentElement.style.overflow = '';
}

function escapeHtml(text) {
    if (!text) return '';
    return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function openCourseModal(course) {
    if (course) {
        document.getElementById('modalHeading').innerText = 'Edit AI Course: ' + course.title;
        document.getElementById('btnSubmitCourse').innerText = 'Save Changes';
        document.getElementById('editCourseId').value = course.id;
        document.getElementById('inpTitle').value = course.title || '';
        document.getElementById('inpSlug').value = course.slug || '';
        document.getElementById('inpTagline').value = course.tagline || '';
        document.getElementById('inpCategory').value = course.category || 'Artificial Intelligence';
        document.getElementById('inpLevel').value = course.level || 'Beginner to Intermediate';
        document.getElementById('inpDuration').value = course.duration || '8 Weeks';
        document.getElementById('inpFee').value = course.fee || '0';
        document.getElementById('inpApplyGst').checked = parseInt(course.apply_gst || 0, 10) === 1;
        document.getElementById('inpActiveFrom').value = course.active_from || '';
        document.getElementById('inpActiveUntil').value = course.active_until || '';
        const liveInput = document.getElementById('inpQuizLiveAt');
        if (liveInput) liveInput.value = course.quiz_live_at ? course.quiz_live_at.replace(' ', 'T').slice(0, 16) : '';
        const prizeInput = document.getElementById('inpPrizeInfo');
        if (prizeInput) prizeInput.value = course.prize_info || '';
        document.getElementById('inpIsStarred').checked = parseInt(course.is_starred || 0, 10) === 1;
        document.getElementById('inpBadge').value = course.badge || '';
        document.getElementById('inpStatus').value = course.status || 'published';
        document.getElementById('inpOverview').value = course.overview || '';
        document.getElementById('inpOutcomes').value = course.outcomes || '';
        document.getElementById('inpCurriculum').value = course.curriculum || '';
        document.getElementById('inpPrerequisites').value = course.prerequisites || '';
        document.getElementById('inpIncludes').value = course.includes || '';
    } else {
        document.getElementById('modalHeading').innerText = 'Publish New AI Course';
        document.getElementById('btnSubmitCourse').innerText = 'Publish Course';
        document.getElementById('editCourseId').value = '';
        document.getElementById('inpTitle').value = '';
        document.getElementById('inpSlug').value = '';
        document.getElementById('inpTagline').value = '';
        document.getElementById('inpCategory').value = 'Artificial Intelligence';
        document.getElementById('inpLevel').value = 'Beginner to Intermediate';
        document.getElementById('inpDuration').value = '8 Weeks';
        document.getElementById('inpFee').value = '4999.00';
        const liveInput = document.getElementById('inpQuizLiveAt');
        if (liveInput) liveInput.value = '';
        const prizeInput = document.getElementById('inpPrizeInfo');
        if (prizeInput) prizeInput.value = '';
        document.getElementById('inpApplyGst').checked = false;
        document.getElementById('inpActiveFrom').value = '';
        document.getElementById('inpActiveUntil').value = '';
        document.getElementById('inpIsStarred').checked = false;
        document.getElementById('inpBadge').value = 'Featured Track';
        document.getElementById('inpStatus').value = 'published';
        document.getElementById('inpOverview').value = '';
        document.getElementById('inpOutcomes').value = '';
        document.getElementById('inpCurriculum').value = '';
        document.getElementById('inpPrerequisites').value = 'Curiosity and interest in Artificial Intelligence.';
        document.getElementById('inpIncludes').value = 'Live Classes, Verified Certificate, Capstone Project';
    }
    updateGstPreview();
    const cm = document.getElementById('courseEditModal');
    if (cm.parentElement !== document.body) document.body.appendChild(cm);
    cm.style.display = 'flex';
    document.body.style.overflow = 'hidden';
    document.documentElement.style.overflow = 'hidden';
}

function updateGstPreview() {
    var base = parseFloat(document.getElementById('inpFee').value || '0') || 0;
    var gst = document.getElementById('inpApplyGst').checked;
    var total = gst ? (base * 1.18) : base;
    document.getElementById('gstPreviewText').innerText = 'Total: ₹' + total.toFixed(2);
}

function closeCourseModal() {
    document.getElementById('courseEditModal').style.display = 'none';
    document.body.style.overflow = '';
    document.documentElement.style.overflow = '';
}

window.addEventListener('click', function(e) {
    if (e.target === document.getElementById('courseEditModal')) {
        closeCourseModal();
    }
    if (e.target === document.getElementById('scholarsModal')) {
        closeScholarsModal();
    }
    if (e.target === document.getElementById('courseFolderModal')) {
        closeCourseFolderModal();
    }
});
</script>

<!-- COURSE FOLDERS & MULTI-FILE NOV 6TH QUIZ UPLOAD MODAL -->
<div id="courseFolderModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.65); z-index:99999; align-items:flex-start; justify-content:center; padding:80px 16px 24px; overflow-y:auto; backdrop-filter:blur(4px);">
    <div style="background:#fff; border:1px solid var(--il-border); border-radius:18px; max-width:720px; width:100%; max-height:calc(100vh - 104px); overflow-y:auto; box-shadow:0 20px 40px rgba(0,0,0,0.25); position:relative; padding:26px;">
        <button type="button" onclick="closeCourseFolderModal()" style="position:absolute; top:18px; right:18px; background:#f1f5f9; border:none; width:32px; height:32px; border-radius:50%; font-size:18px; cursor:pointer;">&times;</button>
        <h2 id="cfModalTitle" style="margin:0 0 6px; font-size:1.3rem;">📂 Manage Course Folders &amp; Quizzes</h2>
        <p class="muted" style="font-size:12.5px; margin:0 0 16px;">Add multiple Nov 6th Template files (.docx / .csv) to any new or existing folder with per-exam &amp; per-question timers.</p>

        <form id="courseFolderForm" onsubmit="handleCourseFolderUpload(event)">
            <input type="hidden" id="cfCourseId" value="">
            <div class="grid grid-2" style="gap:12px; margin-bottom:14px;">
                <div>
                    <label class="label">Folder Name *</label>
                    <input type="text" id="cfFolderName" list="cfFolderSuggestions" class="form-control" required value="General" placeholder="e.g. Current Affairs">
                    <datalist id="cfFolderSuggestions"></datalist>
                </div>
                <div>
                    <label class="label">Competition Group</label>
                    <select id="cfClassLevel" class="form-control">
                        <option value="Universal">Universal (All Groups)</option>
                        <option value="Group A (Classes 1-5)">Group A – Classes 1 to 5</option>
                        <option value="Group B (Classes 6-12)">Group B – Classes 6 to 12</option>
                        <option value="Group C (12th Pass: Civil Services, Teachers, College Students, etc.)">Group C – 12th Pass (Civil Services, Teachers, College Students, etc.)</option>
                    </select>
                </div>
                <div>
                    <label class="label">Timer per Exam (Mins)</label>
                    <input type="number" id="cfDurationMin" class="form-control" value="30" min="0">
                </div>
                <div>
                    <label class="label">Timer per Question (Secs)</label>
                    <input type="number" id="cfPerQSec" class="form-control" value="30" min="0">
                </div>
            </div>

            <div style="background:#FFFBEB; border:2px dashed #F59E0B; border-radius:12px; padding:18px; text-align:center; margin-bottom:14px;">
                <strong style="color:#92400E; display:block; margin-bottom:4px;">Select Multiple Template Files (.docx / .csv)</strong>
                <span class="muted" style="font-size:12px; display:block; margin-bottom:10px;">
                    <a href="/downloads/Nov6_QuizWiz_Format_Template.docx" download style="color:#B45309; font-weight:700;">Download Word Template</a> ·
                    <a href="/downloads/Nov6_QuizWiz_Format_Template.csv" download style="color:#B45309; font-weight:700;">Download CSV Template</a>
                </span>
                <input type="file" id="cfQuizFiles" accept=".docx,.csv" multiple required class="form-control" style="max-width:340px; margin:0 auto;">
            </div>

            <div id="cfStatusMsg" style="font-size:13px; margin-bottom:12px;"></div>
            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" class="btn btn-secondary" onclick="closeCourseFolderModal()">Close</button>
                <button type="submit" id="cfSubmitBtn" class="btn btn-primary">⚡ Upload Quizzes to Folder</button>
            </div>
        </form>

        <div style="margin-top:20px; border-top:1px solid var(--il-border); padding-top:14px;">
            <h4 style="margin:0 0 10px; font-size:14px;">Existing Folders &amp; Quizzes</h4>
            <div id="cfExistingList" class="muted" style="font-size:13px;"><div class="skeleton skeleton-line" style="width:70%;"></div><div class="skeleton skeleton-line" style="width:90%;"></div></div>
        </div>
    </div>
</div>

<script>
async function openCourseFolderModal(courseId, courseTitle) {
    const m = document.getElementById('courseFolderModal');
    if (m.parentElement !== document.body) document.body.appendChild(m);
    document.getElementById('cfCourseId').value = courseId;
    document.getElementById('cfModalTitle').innerText = '📂 Folders & Quizzes: ' + courseTitle;
    document.getElementById('cfStatusMsg').innerHTML = '';
    m.style.display = 'flex';
    document.body.style.overflow = 'hidden';
    document.documentElement.style.overflow = 'hidden';
    await loadCourseFolders(courseId);
}
function closeCourseFolderModal() {
    document.getElementById('courseFolderModal').style.display = 'none';
    document.body.style.overflow = '';
    document.documentElement.style.overflow = '';
}
async function loadCourseFolders(courseId) {
    const listEl = document.getElementById('cfExistingList');
    const dl = document.getElementById('cfFolderSuggestions');
    try {
        const res = await fetch('/school/courses/upload-quiz?course_id=' + courseId);
        const data = await res.json();
        dl.innerHTML = (data.folders || []).map(f => `<option value="${escapeHtml(f)}">`).join('');
        if (!data.quizzes || !data.quizzes.length) {
            listEl.innerHTML = 'No quizzes uploaded to this course yet.';
            return;
        }
        listEl.innerHTML = data.quizzes.map(q => `
            <div style="display:flex; justify-content:space-between; padding:8px 10px; border:1px solid var(--il-border); border-radius:8px; margin-bottom:6px; background:#F8FAFC;">
                <div><strong>${escapeHtml(q.folder_name || 'General')}</strong> / ${escapeHtml(q.title)}</div>
                <div class="muted" style="font-size:12px;">Exam: ${q.duration_minutes}m · Per-Q: ${q.per_question_seconds}s · ${q.total_marks} pts</div>
            </div>
        `).join('');
    } catch (e) {
        listEl.innerHTML = 'Could not load folders.';
    }
}
async function handleCourseFolderUpload(e) {
    e.preventDefault();
    const btn = document.getElementById('cfSubmitBtn');
    const msg = document.getElementById('cfStatusMsg');
    const files = document.getElementById('cfQuizFiles').files;
    if (!files.length) return;

    const fd = new FormData();
    fd.append('csrf', '<?= Helper::e(Session::csrfToken()) ?>');
    fd.append('course_id', document.getElementById('cfCourseId').value);
    fd.append('folder_name', document.getElementById('cfFolderName').value);
    fd.append('class_level', document.getElementById('cfClassLevel').value);
    fd.append('duration_minutes', document.getElementById('cfDurationMin').value);
    fd.append('per_question_seconds', document.getElementById('cfPerQSec').value);
    for (let i = 0; i < files.length; i++) {
        fd.append('quiz_files[]', files[i]);
    }

    btn.disabled = true;
    msg.innerHTML = '<span style="color:#D97706;">Uploading &amp; parsing template files...</span>';
    try {
        const res = await fetch('/school/courses/upload-quiz', { method: 'POST', body: fd });
        const data = await res.json();
        if (data.success) {
            msg.innerHTML = `<span style="color:#16A34A; font-weight:700;">✅ Added ${data.quizzes_created} quiz(zes) (${data.total_questions} questions) to folder "${escapeHtml(data.folder)}"!</span>`;
            document.getElementById('cfQuizFiles').value = '';
            await loadCourseFolders(document.getElementById('cfCourseId').value);
        } else {
            msg.innerHTML = `<span style="color:#DC2626;">❌ ${escapeHtml(data.error || 'Upload failed')}</span>`;
        }
    } catch (err) {
        msg.innerHTML = '<span style="color:#DC2626;">Network error uploading files.</span>';
    }
    btn.disabled = false;
}
</script>

<!-- COURSE CHAPTERS & TICKETS MODAL -->
<div id="chaptersModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.65); z-index:99999; align-items:flex-start; justify-content:center; padding:80px 16px 24px; overflow:hidden; overscroll-behavior:contain; backdrop-filter:blur(4px);">
    <div style="background:#fff; border:1px solid var(--il-border); border-radius:18px; max-width:740px; width:100%; max-height:calc(100vh - 104px); overflow-y:auto; overscroll-behavior:contain; box-shadow:0 20px 40px rgba(0,0,0,0.25); position:relative; padding:26px;">
        <button type="button" onclick="closeChaptersModal()" style="position:absolute; top:18px; right:18px; background:#f1f5f9; border:none; width:32px; height:32px; border-radius:50%; font-size:18px; cursor:pointer;">&times;</button>
        <h2 id="chModalTitle" style="margin:0 0 6px; font-size:1.3rem;">🎫 Chapter Breakdown &amp; Tickets</h2>
        <p class="muted" style="font-size:12.5px; margin:0 0 16px;">Add chapters with class dates, individual ticket prices (for students buying one chapter), teacher notes, and revision tests.</p>

        <form method="POST" action="/school/courses/chapter-save" style="background:#F8FAFC; border:1px solid var(--il-border); border-radius:12px; padding:16px; margin-bottom:18px;">
            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
            <input type="hidden" name="course_id" id="chCourseId" value="">
            <div class="grid grid-3" style="gap:12px; margin-bottom:10px;">
                <div>
                    <label class="label">Chapter Title *</label>
                    <input type="text" name="title" class="form-control" required placeholder="e.g. Ch 1: Quadratic Equations">
                </div>
                <div>
                    <label class="label">Class Date</label>
                    <input type="date" name="class_date" class="form-control">
                </div>
                <div>
                    <label class="label">Chapter Ticket Price (₹)</label>
                    <input type="number" step="0.01" name="ticket_price" class="form-control" value="199.00" min="0">
                </div>
            </div>
            <div class="grid grid-2" style="gap:12px; margin-bottom:10px;">
                <div>
                    <label class="label">Teacher Notes / Class Info</label>
                    <input type="text" name="description" class="form-control" placeholder="Topics covered, homework, or live link...">
                </div>
                <div>
                    <label class="label">Revision Test (After Class)</label>
                    <select name="assessment_id" class="form-control">
                        <option value="">-- No Test Linked --</option>
                        <?php foreach ($schoolAssessments as $sa): ?>
                            <option value="<?= (int)$sa['id'] ?>"><?= Helper::e($sa['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div style="text-align:right;">
                <button type="submit" class="btn btn-sm btn-primary">+ Add Chapter Ticket</button>
            </div>
        </form>

        <h4 style="margin:0 0 10px; font-size:14px;">Existing Chapters</h4>
        <div id="chExistingList" class="muted" style="font-size:13px;"></div>
    </div>
</div>

<script>
const chaptersData = <?= json_encode($chaptersByCourse) ?>;
function openChaptersModal(courseId, courseTitle) {
    const m = document.getElementById('chaptersModal');
    if (m.parentElement !== document.body) document.body.appendChild(m);
    document.getElementById('chCourseId').value = courseId;
    document.getElementById('chModalTitle').innerText = '🎫 Chapters & Tickets: ' + courseTitle;
    const list = chaptersData[courseId] || [];
    const el = document.getElementById('chExistingList');
    if (!list.length) {
        el.innerHTML = 'No chapters added yet.';
    } else {
        el.innerHTML = list.map((ch, idx) => `
            <div style="display:flex; justify-content:space-between; align-items:center; padding:10px 12px; border:1px solid var(--il-border); border-radius:8px; margin-bottom:8px; background:#fff;">
                <div>
                    <strong>${idx + 1}. ${escapeHtml(ch.title)}</strong>
                    <div class="muted" style="font-size:12px;">${ch.class_date ? '📅 ' + escapeHtml(ch.class_date) + ' · ' : ''}${escapeHtml(ch.description || '')}</div>
                    ${ch.assessment_title ? `<div style="font-size:11.5px; color:#2563EB;">📝 Revision Test: ${escapeHtml(ch.assessment_title)}</div>` : ''}
                </div>
                <span class="badge badge-primary" style="font-weight:700;">₹${parseFloat(ch.ticket_price || 0).toFixed(2)}</span>
            </div>
        `).join('');
    }
    m.style.display = 'flex';
    document.body.style.overflow = 'hidden';
    document.documentElement.style.overflow = 'hidden';
}
function closeChaptersModal() {
    document.getElementById('chaptersModal').style.display = 'none';
    document.body.style.overflow = '';
    document.documentElement.style.overflow = '';
}
</script>

<?php if ($isQuizWiz) require \App\Helper::view('quizwiz/_share_modal.php'); ?>

<?php require \App\Helper::view('layouts/footer.php'); ?>
