<?php
use App\Auth;
use App\School;
use App\Helper;

$schoolId = Auth::requireSchoolAdmin();
$school = School::find($schoolId);
if (!$school) { Auth::logout(); Helper::redirect('/login'); }

$status = $_GET['status'] ?? 'pending';
$stPerPage = 30;
$stTotal = School::countUsers($schoolId, 'student', $status ?: null);
$stTotalPages = max(1, (int)ceil($stTotal / $stPerPage));
$stPage = max(1, min($stTotalPages, (int)($_GET['page'] ?? 1)));
$students = School::users($schoolId, 'student', $status ?: null, $stPerPage, ($stPage - 1) * $stPerPage);
$activeTeachers = School::users($schoolId, 'teacher', 'active');

// Batch-load season points & badges for every student in this school
$studentStatsMap = [];
$studentBadgesMap = [];
if (!empty($students)) {
    try {
        \App\SeasonBadges::syncPastSeasonRankBadges($schoolId);
        $sDb = \App\Database::connect();
        $curYr = (int)date('Y');
        $ptsRows = $sDb->prepare("
            SELECT sub.student_user_id,
                   SUM(CASE WHEN YEAR(sub.submitted_at) = ? THEN COALESCE(sub.score_obtained, 0) ELSE 0 END) AS cur_pts,
                   COUNT(DISTINCT sub.assessment_id) AS q_cnt
            FROM assessment_submissions sub
            JOIN academic_assessments aa ON aa.id = sub.assessment_id
            LEFT JOIN aiverse_courses c ON c.id = aa.course_id
            WHERE (aa.school_id = ? OR c.school_id = ?) AND sub.status IN ('submitted','evaluated','late')
            GROUP BY sub.student_user_id
        ");
        $ptsRows->execute([$curYr, $schoolId, $schoolId]);
        foreach ($ptsRows->fetchAll() as $pr) {
            $studentStatsMap[(int)$pr['student_user_id']] = ['pts' => (float)$pr['cur_pts'], 'q' => (int)$pr['q_cnt']];
        }
        $studentIds = array_values(array_unique(array_map(static fn($stRow) => (int)$stRow['id'], $students)));
        if (!empty($studentIds)) {
            $inPh = implode(',', array_fill(0, count($studentIds), '?'));
            $bStmt = $sDb->prepare("SELECT student_user_id, badge_key, season_year, equipped FROM student_season_badges WHERE student_user_id IN ($inPh)");
            $bStmt->execute($studentIds);
            foreach ($bStmt->fetchAll() as $br) {
                $studentBadgesMap[(int)$br['student_user_id']][] = $br;
            }
        }
    } catch (\Throwable $e) {}
}

$pageTitle = 'Students — ' . $school['name'];
require \App\Helper::view('layouts/header.php');
?>
<div class="admin-shell">
    <?php require \App\Helper::view('school/_sidebar.php'); ?>
    <div>
        <div class="dashboard-header" style="flex-wrap:wrap; gap:12px; align-items:center;">
            <div class="dashboard-header-text">
                <span class="kicker">👩‍🎓 STUDENTS</span>
                <h1>Manage your students</h1>
                <p class="muted">Supervise student registrations, academic identifiers, mentors, and account status under <strong><?= Helper::e($school['name']) ?></strong>.</p>
            </div>
            <div style="display:flex; gap:8px; align-items:center;">
                <button type="button" class="btn btn-primary btn-sm" onclick="const el=document.getElementById('manualVerifyCard'); el.style.display=el.style.display==='none'?'block':'none';">✓ Manual Verify / Add Student</button>
                <span class="pill"><?= count($students) ?> shown</span>
            </div>
        </div>

        <div id="manualVerifyCard" class="card mb-3" style="display:none; padding:18px; border-radius:12px;">
            <h3 style="margin:0 0 10px; font-size:15px;">✓ Manually Verify or Create Student Account</h3>
            <p class="muted" style="margin:0 0 12px; font-size:12.5px;">Use this when a student's OTP email could not be delivered — creates &amp; verifies their account immediately.</p>
            <form method="post" action="/school/user-action-handler.php" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; align-items:end;">
                <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                <input type="hidden" name="action" value="manual_create_student">
                <div><label class="label" style="font-size:12px;">Full Name *</label><input type="text" name="full_name" class="form-control" required placeholder="e.g. Randeep Singh"></div>
                <div><label class="label" style="font-size:12px;">Email *</label><input type="email" name="email" class="form-control" required placeholder="student@gmail.com"></div>
                <div><label class="label" style="font-size:12px;">Mobile (10 digits) *</label><input type="text" name="phone" class="form-control" required placeholder="9729948040"></div>
                <div><label class="label" style="font-size:12px;">Class / Group</label><input type="text" name="class_level" class="form-control" placeholder="e.g. Grade 9 / Group B"></div>
                <div><label class="label" style="font-size:12px;">Password (optional)</label><input type="text" name="password" class="form-control" placeholder="Auto-generate if blank"></div>
                <div><button type="submit" class="btn btn-success btn-sm" style="width:100%;">Verify &amp; Activate ✓</button></div>
            </form>
        </div>

        <div class="filters">
            <a href="?status=pending"   class="<?= $status === 'pending'   ? 'active' : '' ?>">Pending</a>
            <a href="?status=active"    class="<?= $status === 'active'    ? 'active' : '' ?>">Approved</a>
            <a href="?status=rejected"  class="<?= $status === 'rejected'  ? 'active' : '' ?>">Rejected</a>
            <a href="?status=suspended" class="<?= $status === 'suspended' ? 'active' : '' ?>">Suspended</a>
            <a href="?status="          class="<?= $status === ''          ? 'active' : '' ?>">All</a>
        </div>

        <?php if (!$students): ?>
            <div class="empty-state">
                <div class="empty-state-icon">👩‍🎓</div>
                <h3>No students in this list</h3>
                <p>When students register under your school, they'll appear here for approval and administration.</p>
            </div>
        <?php else: ?>
            <!-- Mentor Assignment Action Bar (For batches of 15-20 students) -->
            <form id="bulkStudentForm" method="post" action="/school/user-action-handler.php">
                <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                <input type="hidden" name="action" value="assign_mentor">

                <div class="card mb-3" style="padding:14px 20px; border-radius:12px; background:var(--surface-1); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        <span style="font-size:1.2rem;">👨‍🏫</span>
                        <div>
                            <strong style="font-size:13.5px;">Mentor Assignment</strong>
                            <div class="muted" style="font-size:12px;">Select 15–20 students via checkboxes below and assign a dedicated teacher mentor.</div>
                        </div>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <select name="mentor_user_id" id="bulkMentorSelect" class="form-control" style="padding:6px 12px; border-radius:8px; border:1px solid var(--il-border); font-size:13px; max-width:240px;" required>
                            <option value="">— Select Teacher Mentor —</option>
                            <?php foreach ($activeTeachers as $t): ?>
                                <option value="<?= (int)$t['id'] ?>">
                                    <?= Helper::e($t['full_name'] ?: $t['email']) ?>
                                    <?php if (!empty($t['expert_field'])): ?> (<?= Helper::e($t['expert_field']) ?>)<?php endif; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-primary btn-sm" onclick="return validateBulkSelection()">
                            Assign Mentor to Selected
                        </button>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="data">
                        <thead>
                            <tr>
                                <th style="width:36px; text-align:center;">
                                    <input type="checkbox" id="selectAllCheckbox" onclick="toggleSelectAll(this)" style="cursor:pointer;">
                                </th>
                                <th>#</th>
                                <th>Student</th>
                                <th>School &amp; Class</th>
                                <th>Points &amp; Badges</th>
                                <th>Reg. No</th>
                                <th>Roll No</th>
                                <th>Mentor</th>
                                <th>Location</th>
                                <th>Status</th>
                                <th>Joined</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php $sIdx = 1; foreach ($students as $s): ?>
                            <tr>
                                <td style="text-align:center;">
                                    <input type="checkbox" name="student_ids[]" value="<?= (int)$s['id'] ?>" class="student-chk" style="cursor:pointer;">
                                </td>
                                <td><?= $sIdx++ ?></td>
                                <td>
                                    <div class="flex" style="gap:.6rem; align-items:center;">
                                        <?php if (!empty($s['avatar'])): ?>
                                            <img class="avatar" src="<?= Helper::e($s['avatar']) ?>" alt="">
                                        <?php else: ?>
                                            <span class="avatar avatar-initial" data-role="student">
                                                <?= Helper::e(mb_strtoupper(mb_substr($s['full_name'] ?: $s['email'], 0, 1))) ?>
                                            </span>
                                        <?php endif; ?>
                                        <div>
                                            <strong><?= Helper::e($s['full_name'] ?: '—') ?></strong><br>
                                            <span class="muted" style="font-size:.82rem"><?= Helper::e($s['email']) ?></span>
                                            <span class="muted" style="font-size:.75rem; margin-left:4px;">(ID: #<?= (int)$s['id'] ?>)</span>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php if (!empty($s['school_name'])): ?>
                                        <div style="font-weight:700; font-size:12.5px;"><?= Helper::e($s['school_name']) ?></div>
                                    <?php endif; ?>
                                    <strong><?= Helper::e($s['current_class'] ?: '—') ?></strong>
                                </td>
                                <td>
                                    <?php
                                        $sid = (int)$s['id'];
                                        $sPts = $studentStatsMap[$sid]['pts'] ?? 0;
                                        $sQ   = $studentStatsMap[$sid]['q'] ?? 0;
                                        $sRankBadges = $studentBadgesMap[$sid] ?? [];
                                    ?>
                                    <div style="font-weight:800; font-size:12.5px; color:var(--il-primary);"><?= (float)$sPts ?> pts</div>
                                    <div style="display:flex; gap:3px; flex-wrap:wrap; margin-top:2px; align-items:center;">
                                        <?php $renderedBadges = []; ?>
                                        <?php foreach ($sRankBadges as $rb): ?>
                                            <?php
                                                $bk = (string)$rb['badge_key'];
                                                if (isset($renderedBadges[$bk])) continue;
                                                $renderedBadges[$bk] = true;
                                            ?>
                                            <span title="<?= Helper::e(\App\SeasonBadges::badgeMeta($bk, !empty($rb['season_year']) ? (int)$rb['season_year'] : null)['title']) ?>"><?= \App\SeasonBadges::renderBadgeSvg($bk, !empty($rb['season_year']) ? (int)$rb['season_year'] : null, 24) ?></span>
                                        <?php endforeach; ?>
                                        <?php foreach (\App\SeasonBadges::MILESTONES as $mk => $mm): ?>
                                            <?php if (!isset($renderedBadges[$mk]) && $sQ >= $mm['req_quizzes'] && $sPts >= $mm['req_points']): ?>
                                                <?php $renderedBadges[$mk] = true; ?>
                                                <span title="<?= Helper::e($mm['title']) ?>"><?= \App\SeasonBadges::renderBadgeSvg($mk, null, 22) ?></span>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                        <?php foreach (\App\SeasonBadges::getCustomBadges($schoolId) as $ck => $cm): ?>
                                            <?php if (!isset($renderedBadges[$ck]) && $sQ >= (int)$cm['min_quizzes'] && $sPts >= (int)$cm['min_points']): ?>
                                                <?php $renderedBadges[$ck] = true; ?>
                                                <span title="<?= Helper::e((string)$cm['title']) ?>"><?= \App\SeasonBadges::renderBadgeSvg($ck, null, 22) ?></span>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if (!empty($s['registration_number'])): ?>
                                        <span class="pill" style="font-size:0.6875rem; font-weight:600; background:rgba(37,99,235,0.08); color:var(--il-primary);">
                                            <?= Helper::e($s['registration_number']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($s['roll_number'])): ?>
                                        <span style="font-weight:700;"><?= Helper::e($s['roll_number']) ?></span>
                                    <?php else: ?>
                                        <span class="muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($s['mentor_name'])): ?>
                                        <span class="badge" style="background:#f3e8ff; color:#6b21a8; font-size:0.72rem; font-weight:600;">
                                            👨‍🏫 <?= Helper::e($s['mentor_name']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="muted" style="font-size:0.75rem;">Unassigned</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= Helper::e($s['city'] ?: '—') ?><?= $s['state'] ? ', ' . Helper::e($s['state']) : '' ?></td>
                                <td>
                                    <span class="badge badge-<?= $s['status'] === 'active' ? 'success' : ($s['status'] === 'pending' ? 'primary' : ($s['status'] === 'suspended' ? 'muted' : 'danger')) ?>">
                                        <?= Helper::e($s['status']) ?>
                                    </span>
                                </td>
                                <td><?= date('d M Y', strtotime($s['created_at'])) ?></td>
                                <td>
                                    <div class="flex" style="gap:.3rem;flex-wrap:wrap">
                                        <?php if ($s['status'] === 'pending'): ?>
                                            <button type="submit" form="actionForm_<?= (int)$s['id'] ?>" class="btn btn-success btn-sm">Approve</button>
                                            <button type="submit" form="actionFormReject_<?= (int)$s['id'] ?>" class="btn btn-danger btn-sm">Reject</button>
                                        <?php elseif (empty($s['phone_verified_at']) || empty($s['email_verified_at'])): ?>
                                            <button type="submit" form="actionFormVerify_<?= (int)$s['id'] ?>" class="btn btn-success btn-sm" title="Mark email &amp; phone verified">✓ Verify</button>
                                        <?php endif; ?>

                                        <?php if ($s['status'] === 'suspended'): ?>
                                            <button type="submit" form="actionFormReactivate_<?= (int)$s['id'] ?>" class="btn btn-success btn-sm">Reactivate</button>
                                        <?php endif; ?>

                                        <?php if ($s['status'] === 'active'): ?>
                                            <a class="btn btn-ghost btn-sm" href="/student?id=<?= (int)$s['id'] ?>">View</a>
                                            <a class="btn btn-outline-primary btn-sm" href="/school/student-performance?student_id=<?= (int)$s['id'] ?>" title="Performance &amp; Badges">📊 Report</a>
                                            <a class="btn btn-outline-primary btn-sm" href="/profile?user_id=<?= (int)$s['id'] ?>" title="Edit Student Profile">✏️ Edit</a>
                                            <a class="btn btn-secondary btn-sm" href="/school/report-card?student_id=<?= (int)$s['id'] ?>" target="_blank" title="Generate Academic Report Card">📄 Report Card</a>
                                            <button type="submit" form="actionFormSuspend_<?= (int)$s['id'] ?>" class="btn btn-ghost btn-sm" onclick="return confirm('Suspend this student account?')">Suspend</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </form>

            <!-- Independent per-row action forms -->
            <?php foreach ($students as $s): ?>
                <?php if ($s['status'] === 'pending'): ?>
                    <form id="actionForm_<?= (int)$s['id'] ?>" method="post" action="/school/user-action-handler.php" style="display:none;">
                        <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                        <input type="hidden" name="user_id" value="<?= (int)$s['id'] ?>">
                        <input type="hidden" name="action" value="approve">
                    </form>
                    <form id="actionFormReject_<?= (int)$s['id'] ?>" method="post" action="/school/user-action-handler.php" style="display:none;">
                        <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                        <input type="hidden" name="user_id" value="<?= (int)$s['id'] ?>">
                        <input type="hidden" name="action" value="reject">
                    </form>
                <?php elseif ($s['status'] === 'suspended'): ?>
                    <form id="actionFormReactivate_<?= (int)$s['id'] ?>" method="post" action="/school/user-action-handler.php" style="display:none;">
                        <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                        <input type="hidden" name="user_id" value="<?= (int)$s['id'] ?>">
                        <input type="hidden" name="action" value="reactivate">
                    </form>
                <?php elseif ($s['status'] === 'active'): ?>
                    <?php if (empty($s['phone_verified_at']) || empty($s['email_verified_at'])): ?>
                        <form id="actionFormVerify_<?= (int)$s['id'] ?>" method="post" action="/school/user-action-handler.php" style="display:none;">
                            <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                            <input type="hidden" name="user_id" value="<?= (int)$s['id'] ?>">
                            <input type="hidden" name="action" value="verify">
                        </form>
                    <?php endif; ?>
                    <form id="actionFormSuspend_<?= (int)$s['id'] ?>" method="post" action="/school/user-action-handler.php" style="display:none;">
                        <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                        <input type="hidden" name="user_id" value="<?= (int)$s['id'] ?>">
                        <input type="hidden" name="action" value="suspend">
                    </form>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($stTotalPages > 1): ?>
                <?php $stBase = $status ? ('?status=' . urlencode($status) . '&') : '?'; ?>
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:16px; padding-top:14px; border-top:1px solid var(--il-border); font-size:13px;">
                    <span class="muted">Showing <?= (($stPage - 1) * $stPerPage) + 1 ?>–<?= min($stPage * $stPerPage, $stTotal) ?> of <strong><?= $stTotal ?></strong> students</span>
                    <div style="display:flex; gap:8px;">
                        <?php if ($stPage > 1): ?>
                            <a href="<?= $stBase ?>page=<?= $stPage - 1 ?>" class="btn btn-secondary btn-sm">← Prev</a>
                        <?php endif; ?>
                        <span class="badge" style="padding:6px 12px;">Page <?= $stPage ?> / <?= $stTotalPages ?></span>
                        <?php if ($stPage < $stTotalPages): ?>
                            <a href="<?= $stBase ?>page=<?= $stPage + 1 ?>" class="btn btn-secondary btn-sm">Next →</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<script>
function toggleSelectAll(source) {
    document.querySelectorAll('.student-chk').forEach(c => c.checked = source.checked);
}
function validateBulkSelection() {
    const checked = document.querySelectorAll('.student-chk:checked');
    if (checked.length === 0) {
        alert('Please select at least one student using the checkboxes.');
        return false;
    }
    const mentor = document.getElementById('bulkMentorSelect').value;
    if (!mentor) {
        alert('Please select a teacher mentor from the dropdown.');
        return false;
    }
    return confirm('Assign the selected mentor to ' + checked.length + ' student(s)?');
}
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>