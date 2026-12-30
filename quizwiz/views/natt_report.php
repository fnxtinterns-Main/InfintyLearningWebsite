<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\Helper;
use App\NattDiagnostic;
use App\Session;

Auth::requireLogin();
$user     = Auth::user();
$role     = (string)($user['role'] ?? '');
$schoolId = (int)($user['school_id'] ?? 0);
$db       = Database::connect();
NattDiagnostic::ensureTable($db);

$isStaff = false;
$studentId = 0;

if ($role === 'student') {
    // Students can only view their own report (ignore any ?student_id= parameter)
    $studentId = (int)$user['id'];
} elseif (Auth::isSuperAdmin()) {
    $isStaff = true;
    $studentId = (int)($_GET['student_id'] ?? 0);
} elseif (in_array($role, ['school_admin', 'admin', 'teacher'], true) && ($user['status'] ?? '') === 'active' && $schoolId > 0) {
    $isStaff = true;
    $reqId = (int)($_GET['student_id'] ?? 0);
    if ($reqId > 0) {
        $chk = $db->prepare("SELECT 1 FROM users WHERE id = ? AND role = 'student' AND school_id = ? LIMIT 1");
        $chk->execute([$reqId, $schoolId]);
        $studentId = $chk->fetch() ? $reqId : 0;
    }
} else {
    Helper::redirect('/dashboard');
}

$flashErr = null;
$flashOk  = null;

// Staff can record a new NATT diagnostic assessment for a student in scope
if ($isStaff && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_natt') {
    if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        $flashErr = 'Invalid security token. Please refresh and try again.';
    } else {
        $targetId = (int)($_POST['student_user_id'] ?? 0);
        $validTarget = false;
        if ($targetId > 0) {
            if (Auth::isSuperAdmin()) {
                $chk = $db->prepare("SELECT school_id FROM users WHERE id = ? AND role = 'student' LIMIT 1");
                $chk->execute([$targetId]);
            } else {
                $chk = $db->prepare("SELECT school_id FROM users WHERE id = ? AND role = 'student' AND school_id = ? LIMIT 1");
                $chk->execute([$targetId, $schoolId]);
            }
            $rowTarget = $chk->fetch(PDO::FETCH_ASSOC);
            if ($rowTarget) {
                $validTarget = true;
                $targetSchoolId = !empty($rowTarget['school_id']) ? (int)$rowTarget['school_id'] : null;
            }
        }
        if (!$validTarget) {
            $flashErr = 'Selected student is invalid or outside your school.';
        } else {
            try {
                $rawScores = [
                    'verbal_ability'        => $_POST['verbal_ability'] ?? null,
                    'quantitative_aptitude' => $_POST['quantitative_aptitude'] ?? null,
                    'reasoning'             => $_POST['reasoning'] ?? null,
                    'reading_comprehension' => $_POST['reading_comprehension'] ?? null,
                    'gk_gs_current_affairs' => $_POST['gk_gs_current_affairs'] ?? null,
                ];
                $assessedAt = trim((string)($_POST['assessed_at'] ?? date('Y-m-d')));
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $assessedAt)) {
                    $assessedAt = date('Y-m-d');
                }
                NattDiagnostic::saveAssessment($db, $targetId, $targetSchoolId, $rawScores, $assessedAt, (int)$user['id']);
                $studentId = $targetId;
                $flashOk = 'NATT diagnostic assessment saved successfully.';
            } catch (\Throwable $e) {
                $flashErr = $e->getMessage();
            }
        }
    }
}

$staffStudents = [];
if ($isStaff) {
    if (Auth::isSuperAdmin()) {
        $stStmt = $db->query("SELECT u.id, COALESCE(NULLIF(s.full_name, ''), u.email) AS name, u.email FROM users u LEFT JOIN students s ON s.user_id = u.id WHERE u.role = 'student' ORDER BY name ASC LIMIT 500");
    } else {
        $stStmt = $db->prepare("SELECT u.id, COALESCE(NULLIF(s.full_name, ''), u.email) AS name, u.email FROM users u LEFT JOIN students s ON s.user_id = u.id WHERE u.role = 'student' AND u.school_id = ? ORDER BY name ASC LIMIT 500");
        $stStmt->execute([$schoolId]);
    }
    $staffStudents = $stStmt->fetchAll(PDO::FETCH_ASSOC);
    if ($studentId === 0 && !empty($staffStudents)) {
        $studentId = (int)$staffStudents[0]['id'];
    }
}

$isSampleMode = $isStaff && (($_GET['sample'] ?? '') === 'rajni');
$report = null;

if ($isSampleMode) {
    $report = NattDiagnostic::analyze([
        'verbal_ability'        => 52,
        'quantitative_aptitude' => 89,
        'reasoning'             => 67,
        'reading_comprehension' => 55,
        'gk_gs_current_affairs' => 27,
    ], [
        'student_name'  => 'Rajni Jaiswal (Sample Fixture)',
        'student_group' => 'Group C',
        'assessed_at'   => date('Y-m-d'),
    ], $db, 0);
} elseif ($studentId > 0) {
    $rec = NattDiagnostic::getLatestForStudent($db, $studentId);
    if ($rec) {
        $stInfo = Auth::findStudentByUserId($studentId);
        $uStmt  = $db->prepare("SELECT email FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$studentId]);
        $uEmail = (string)($uStmt->fetchColumn() ?: 'Student');
        $stName = trim((string)($stInfo['full_name'] ?? '')) ?: $uEmail;
        $scores = json_decode((string)$rec['scores_json'], true) ?: [];
        $report = NattDiagnostic::analyze($scores, [
            'student_name'  => $stName,
            'student_group' => $rec['student_group'] ?: 'Group C',
            'assessed_at'   => $rec['assessed_at'],
        ], $db, $studentId, (string)$rec['assessment_version']);
    }
}

$cfg = NattDiagnostic::getConfig();
$pageTitle = 'NATT Diagnostic Assessment Report — QuizWiz';
require Helper::view('layouts/header.php');
?>
<style>
.natt-wrap { max-width: 1120px; margin: 0 auto; padding: 24px 16px 48px; }
.natt-card { background: var(--surface-1, #fff); border: 1px solid var(--il-border, #E5E7EB); border-radius: 16px; padding: 20px; margin-bottom: 18px; box-shadow: 0 2px 10px rgba(0,0,0,0.03); }
.natt-grid-4 { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.natt-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.natt-kpi { padding: 14px; border-radius: 12px; border: 1px solid var(--il-border, #E5E7EB); background: var(--surface-2, #F9FAFB); }
.natt-badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; }
.natt-legend { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 12px; font-size: 12px; }
.natt-legend-item { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; border: 1px solid var(--il-border, #E5E7EB); }
.natt-dot { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }
.natt-chart-box { position: relative; height: 340px; width: 100%; }
@media (max-width: 820px) {
    .natt-grid-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .natt-grid-2 { grid-template-columns: 1fr; }
}
@media print {
    header, .navbar, .no-print, footer { display: none !important; }
    .natt-wrap { padding: 0; max-width: 100%; }
    .natt-card { break-inside: avoid; box-shadow: none; border: 1px solid #D1D5DB; }
}
</style>

<div class="natt-wrap">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
        <div>
            <span class="natt-badge" style="background:#FFF7ED; color:#C2410C; border:1px solid #FDBA74;">📊 NATT DIAGNOSTIC &amp; IMPROVEMENT SYSTEM</span>
            <h1 style="margin:6px 0 2px; font-size:1.6rem;">National Aptitude &amp; Talent Test (NATT) Report</h1>
            <p class="muted" style="margin:0; font-size:0.9rem;">Group C Diagnostic Performance, Personalized Study Plan &amp; Next Recommended Quiz</p>
        </div>
        <div class="no-print" style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="/dashboard" class="btn btn-sm btn-ghost">← Back to Dashboard</a>
            <?php if ($isStaff): ?>
                <a href="/natt-report?sample=rajni" class="btn btn-sm btn-ghost">🧪 Sample Fixture (Rajni)</a>
            <?php endif; ?>
            <?php if ($report): ?>
                <button type="button" onclick="window.print()" class="btn btn-sm btn-primary">🖨️ Download PDF / Print</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flashErr): ?>
        <div class="natt-card" style="background:#FEF2F2; border-color:#FCA5A5; color:#991B1B;"><?= Helper::e($flashErr) ?></div>
    <?php elseif ($flashOk): ?>
        <div class="natt-card" style="background:#ECFDF5; border-color:#6EE7B7; color:#065F46;"><?= Helper::e($flashOk) ?></div>
    <?php endif; ?>

    <?php if ($isStaff): ?>
        <div class="natt-card no-print">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:12px;">
                <form method="get" action="/natt-report" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <label style="font-weight:700; font-size:13px;">View Student:</label>
                    <select name="student_id" class="form-control" onchange="this.form.submit()" style="min-width:240px;">
                        <?php foreach ($staffStudents as $st): ?>
                            <option value="<?= (int)$st['id'] ?>" <?= (int)$st['id'] === $studentId && !$isSampleMode ? 'selected' : '' ?>>
                                <?= Helper::e($st['name']) ?> (<?= Helper::e($st['email']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <button type="button" class="btn btn-sm btn-primary" onclick="document.getElementById('nattEntryForm').style.display = document.getElementById('nattEntryForm').style.display === 'none' ? 'block' : 'none'">+ Record NATT Scores</button>
            </div>
            <form id="nattEntryForm" method="post" action="/natt-report" style="display:none; border-top:1px solid var(--il-border,#E5E7EB); padding-top:14px;">
                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                <input type="hidden" name="action" value="save_natt">
                <div class="natt-grid-4" style="margin-bottom:10px;">
                    <div>
                        <label style="font-size:12px; font-weight:700;">Student</label>
                        <select name="student_user_id" class="form-control" required>
                            <?php foreach ($staffStudents as $st): ?>
                                <option value="<?= (int)$st['id'] ?>" <?= (int)$st['id'] === $studentId ? 'selected' : '' ?>><?= Helper::e($st['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="font-size:12px; font-weight:700;">Assessment Date</label>
                        <input type="date" name="assessed_at" value="<?= date('Y-m-d') ?>" class="form-control" required>
                    </div>
                    <?php foreach ($cfg['skills'] as $skKey => $skMeta): ?>
                        <div>
                            <label style="font-size:12px; font-weight:700;"><?= Helper::e($skMeta['label']) ?> (0–100)</label>
                            <input type="number" name="<?= Helper::e($skKey) ?>" min="0" max="100" step="1" class="form-control" required>
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="btn btn-sm btn-primary">Save Student Assessment</button>
            </form>
        </div>
    <?php endif; ?>

    <?php if (!$report): ?>
        <div class="natt-card" style="text-align:center; padding:40px 20px;">
            <div style="font-size:2.2rem; margin-bottom:8px;">📋</div>
            <h2 style="margin:0 0 6px;">No NATT Diagnostic Assessment Recorded Yet</h2>
            <p class="muted" style="max-width:520px; margin:0 auto 16px;">Once your Group C NATT scores are recorded by your coordinator, your interactive Skills vs. Scores graph, improvement plan, and next recommended quiz will appear here.</p>
            <a href="/daily-quiz" class="btn btn-primary btn-sm">⚡ Practice Today's Daily Quiz</a>
        </div>
    <?php else: ?>
        <!-- 1. Student Information -->
        <div class="natt-card">
            <h2 style="margin:0 0 12px; font-size:1.1rem;">1. Student Information</h2>
            <div class="natt-grid-4">
                <div class="natt-kpi"><div class="muted" style="font-size:12px;">Student Name</div><strong><?= Helper::e($report['student_name']) ?></strong></div>
                <div class="natt-kpi"><div class="muted" style="font-size:12px;">Assessment Name</div><strong><?= Helper::e($report['assessment_name']) ?></strong></div>
                <div class="natt-kpi"><div class="muted" style="font-size:12px;">Assessment Date</div><strong><?= Helper::e($report['assessed_at']) ?></strong></div>
                <div class="natt-kpi"><div class="muted" style="font-size:12px;">Student Group</div><strong><?= Helper::e($report['student_category']) ?></strong></div>
            </div>
        </div>

        <!-- 2. Overall Performance -->
        <div class="natt-card">
            <h2 style="margin:0 0 12px; font-size:1.1rem;">2. Overall Performance</h2>
            <div class="natt-grid-4" style="margin-bottom:12px;">
                <div class="natt-kpi"><div class="muted" style="font-size:12px;">Total Score</div><strong style="font-size:1.35rem;"><?= Helper::e((string)$report['total_obtained']) ?> / <?= (int)$report['total_max'] ?></strong></div>
                <div class="natt-kpi"><div class="muted" style="font-size:12px;">Overall Percentage</div><strong style="font-size:1.35rem;"><?= Helper::e((string)$report['overall_percentage']) ?>%</strong></div>
                <div class="natt-kpi"><div class="muted" style="font-size:12px;">Strongest Skill</div><strong><?= Helper::e($report['strongest_skill']['label']) ?> (<?= Helper::e((string)$report['strongest_skill']['score']) ?>)</strong></div>
                <div class="natt-kpi"><div class="muted" style="font-size:12px;">Weakest Skill</div><strong><?= Helper::e($report['weakest_skill']['label']) ?> (<?= Helper::e((string)$report['weakest_skill']['score']) ?>)</strong></div>
            </div>
            <p style="margin:0 0 10px; font-size:0.95rem;"><?= Helper::e($report['overall_summary']) ?></p>
            <div style="display:flex; flex-wrap:wrap; gap:8px; font-size:12px;">
                <?php foreach ($report['band_counts'] as $bName => $bCnt): ?>
                    <span class="natt-badge" style="background:var(--surface-2,#F3F4F6); border:1px solid var(--il-border,#E5E7EB);"><?= Helper::e($bName) ?>: <?= (int)$bCnt ?></span>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- 3. Skills vs. Scores Interactive Bar Graph -->
        <div class="natt-card">
            <h2 style="margin:0 0 4px; font-size:1.1rem;">3. Skills vs. Scores (Characteristics vs. Competence)</h2>
            <p class="muted" style="margin:0 0 12px; font-size:0.85rem;">Grouped comparison of Total Marks (100) vs. Marks Obtained (0–100), colored by performance band.</p>
            <div class="natt-chart-box">
                <canvas id="nattChart" aria-label="NATT Skills vs Scores Grouped Bar Chart" role="img"></canvas>
            </div>
            <div class="natt-legend" aria-label="Performance Band Legend">
                <span class="natt-legend-item"><span class="natt-dot" style="background:#4B5563;"></span> Total Marks (100)</span>
                <span class="natt-legend-item"><span class="natt-dot" style="background:#DC2626;"></span> 0–49: Below Average (Red)</span>
                <span class="natt-legend-item"><span class="natt-dot" style="background:#EAB308;"></span> 50–65: Moderate (Yellow)</span>
                <span class="natt-legend-item"><span class="natt-dot" style="background:#16A34A;"></span> 66–85: High (Green)</span>
                <span class="natt-legend-item"><span class="natt-dot" style="background:#2563EB;"></span> 86–100: Very High (Blue)</span>
            </div>
            <details style="margin-top:12px;">
                <summary style="cursor:pointer; font-size:13px; font-weight:600;">Accessible Textual Score Table</summary>
                <table style="width:100%; border-collapse:collapse; margin-top:8px; font-size:13px;">
                    <thead>
                        <tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);">
                            <th style="padding:6px;">Skill (Characteristic)</th>
                            <th style="padding:6px;">Marks Obtained</th>
                            <th style="padding:6px;">Total Marks</th>
                            <th style="padding:6px;">Performance Band</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($report['skills'] as $sk): ?>
                            <tr style="border-bottom:1px solid var(--il-border,#E5E7EB);">
                                <td style="padding:6px;"><?= Helper::e($sk['label']) ?></td>
                                <td style="padding:6px;"><strong><?= Helper::e((string)$sk['score']) ?></strong></td>
                                <td style="padding:6px;"><?= (int)$sk['max_marks'] ?></td>
                                <td style="padding:6px;"><span class="natt-badge" style="background:<?= Helper::e($sk['bg_hex']) ?>; color:<?= Helper::e($sk['text_hex']) ?>;"><?= Helper::e($sk['band']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
        </div>

        <!-- 4 & 5. Strength Analysis & Improvement Areas -->
        <div class="natt-grid-2">
            <div class="natt-card">
                <h2 style="margin:0 0 10px; font-size:1.1rem;">4. Strength Analysis (High &amp; Very High)</h2>
                <?php if (empty($report['strengths'])): ?>
                    <p class="muted">No skills are currently in the High or Very High bands yet. Follow the improvement plan below to build your strengths.</p>
                <?php else: ?>
                    <?php foreach ($report['strengths'] as $idx => $s): ?>
                        <div style="padding:10px 12px; border-radius:10px; border:1px solid var(--il-border,#E5E7EB); margin-bottom:8px;">
                            <div style="display:flex; justify-content:space-between; align-items:center;">
                                <strong><?= Helper::e($s['label']) ?><?= $idx === 0 ? ' ⭐ Strongest' : '' ?></strong>
                                <span class="natt-badge" style="background:<?= Helper::e($s['bg_hex']) ?>; color:<?= Helper::e($s['text_hex']) ?>;"><?= Helper::e((string)$s['score']) ?>/100 · <?= Helper::e($s['band']) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="natt-card">
                <h2 style="margin:0 0 10px; font-size:1.1rem;">5. Improvement Areas (Priority Order)</h2>
                <?php if (empty($report['improvement_areas'])): ?>
                    <p class="muted">All 5 skills are in High or Very High bands. Keep maintaining consistency!</p>
                <?php else: ?>
                    <?php foreach ($report['improvement_areas'] as $idx => $w): ?>
                        <div style="padding:10px 12px; border-radius:10px; border:1px solid var(--il-border,#E5E7EB); margin-bottom:8px;">
                            <div style="display:flex; justify-content:space-between; align-items:center;">
                                <strong>#<?= $idx + 1 ?> <?= Helper::e($w['label']) ?><?= $idx === 0 ? ' (Critical Focus)' : '' ?></strong>
                                <span class="natt-badge" style="background:<?= Helper::e($w['bg_hex']) ?>; color:<?= Helper::e($w['text_hex']) ?>;"><?= Helper::e((string)$w['score']) ?>/100 · <?= Helper::e($w['band']) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- 6. Personalized Improvement Plan -->
        <div class="natt-card">
            <h2 style="margin:0 0 12px; font-size:1.1rem;">6. Personalized Improvement Plan</h2>
            <div class="natt-grid-2">
                <?php foreach ($report['improvement_plan'] as $pl): ?>
                    <div style="padding:14px; border-radius:12px; border:1px solid var(--il-border,#E5E7EB);">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px;">
                            <strong><?= Helper::e($pl['skill']) ?></strong>
                            <span class="natt-badge" style="background:<?= Helper::e($pl['band_bg']) ?>; color:<?= Helper::e($pl['band_text']) ?>;"><?= Helper::e((string)$pl['current_score']) ?> (<?= Helper::e($pl['current_band']) ?>)</span>
                        </div>
                        <div style="font-size:12px; margin-bottom:6px;">
                            <strong>Focus:</strong> <?= Helper::e($pl['focus']) ?><br>
                            <strong>Target:</strong> <?= Helper::e($pl['target_label']) ?> · <strong>Frequency:</strong> <?= Helper::e($pl['practice_frequency']) ?>
                        </div>
                        <ul style="margin:0 0 6px 18px; padding:0; font-size:13px;">
                            <?php foreach ($pl['activities'] as $act): ?>
                                <li><?= Helper::e($act) ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <div class="muted" style="font-size:12px;"><strong>Progress Check:</strong> <?= Helper::e($pl['measurement']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- 7. Next Recommended Quiz -->
        <?php $rec = $report['next_recommendation']; ?>
        <div class="natt-card">
            <h2 style="margin:0 0 10px; font-size:1.1rem;">7. Next Recommended Quiz</h2>
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div>
                    <div style="font-size:13px;" class="muted">Priority Skill Category: <strong><?= Helper::e($rec['skill_label']) ?></strong> (<?= Helper::e((string)$rec['current_score']) ?>/100 · <?= Helper::e($rec['current_band']) ?>)</div>
                    <div style="font-size:1.05rem; font-weight:700; margin:4px 0;">
                        <?= $rec['quiz_available'] ? Helper::e($rec['quiz_title']) : 'No Matching Published Quiz Available Yet' ?>
                    </div>
                    <div style="font-size:13px;" class="muted">
                        Recommended Difficulty: <strong><?= Helper::e($rec['difficulty']) ?></strong> · Status: <strong><?= Helper::e(ucwords(str_replace('_', ' ', $rec['tracking_status']))) ?></strong>
                    </div>
                    <p style="margin:6px 0 0; font-size:13px;"><?= Helper::e($rec['message']) ?></p>
                </div>
                <?php if ($rec['quiz_available'] && !empty($rec['start_url'])): ?>
                    <a href="<?= Helper::e($rec['start_url']) ?>" class="btn btn-primary no-print">🚀 Start Recommended Quiz →</a>
                <?php endif; ?>
            </div>
        </div>

        <!-- 8. Benchmark Disclaimer -->
        <div class="natt-card" style="background:var(--surface-2,#F9FAFB);">
            <h2 style="margin:0 0 6px; font-size:1rem;">8. Benchmark Disclaimer</h2>
            <p class="muted" style="margin:0; font-size:12.5px; line-height:1.55;"><?= Helper::e($report['disclaimer']) ?></p>
        </div>
    <?php endif; ?>
</div>

<?php if ($report): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
(function () {
    const canvas = document.getElementById('nattChart');
    if (!canvas || typeof Chart === 'undefined') return;

    const skills = <?= json_encode($report['skills'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const labels = skills.map(s => s.short_label);
    const totalData = skills.map(s => s.max_marks);
    const obtainedData = skills.map(s => s.score);
    const obtainedColors = skills.map(s => s.hex);

    const valueLabelsPlugin = {
        id: 'nattValueLabels',
        afterDatasetsDraw(chart) {
            const { ctx } = chart;
            ctx.save();
            ctx.font = 'bold 11px sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'bottom';
            chart.data.datasets.forEach((ds, dsIdx) => {
                const meta = chart.getDatasetMeta(dsIdx);
                meta.data.forEach((bar, idx) => {
                    const val = ds.data[idx];
                    ctx.fillStyle = dsIdx === 0 ? '#4B5563' : '#111827';
                    ctx.fillText(String(val), bar.x, bar.y - 4);
                });
            });
            ctx.restore();
        }
    };

    new Chart(canvas, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [
                {
                    label: 'Total Marks',
                    data: totalData,
                    backgroundColor: '#4B5563',
                    borderRadius: 6,
                    barPercentage: 0.72,
                    categoryPercentage: 0.7
                },
                {
                    label: 'Marks Obtained',
                    data: obtainedData,
                    backgroundColor: obtainedColors,
                    borderRadius: 6,
                    barPercentage: 0.72,
                    categoryPercentage: 0.7
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                x: {
                    title: { display: true, text: 'Characteristics (NATT Skills)', font: { weight: 'bold' } },
                    grid: { display: false }
                },
                y: {
                    min: 0,
                    max: 110,
                    ticks: { stepSize: 20, callback: v => v <= 100 ? v : '' },
                    title: { display: true, text: 'Competence (0–100)', font: { weight: 'bold' } }
                }
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label(ctx) {
                            const s = skills[ctx.dataIndex];
                            if (ctx.datasetIndex === 0) return 'Total Marks: ' + s.max_marks;
                            return 'Obtained: ' + s.score + '/' + s.max_marks + ' (' + s.band + ')';
                        }
                    }
                }
            }
        },
        plugins: [valueLabelsPlugin]
    });
})();
</script>
<?php endif; ?>

<?php require Helper::view('layouts/footer.php'); ?>
