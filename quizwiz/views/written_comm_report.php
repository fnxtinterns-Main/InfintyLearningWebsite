<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\Helper;
use App\WrittenCommunication;

Auth::requireLogin();
$user     = Auth::user();
$role     = (string)($user['role'] ?? '');
$schoolId = (int)($user['school_id'] ?? 0);
$db       = Database::connect();
WrittenCommunication::ensureTables($db);

$isStaff = false;
$restrictStudentId = null;
$attemptId = (int)($_GET['attempt_id'] ?? 0);

if ($role === 'student') {
    $restrictStudentId = (int)$user['id'];
    if ($attemptId <= 0) {
        $latest = WrittenCommunication::getLatestForStudent($db, $restrictStudentId);
        $attemptId = $latest ? (int)$latest['id'] : 0;
    }
} elseif (Auth::isSuperAdmin() || (in_array($role, ['school_admin', 'admin', 'teacher'], true) && ($user['status'] ?? '') === 'active')) {
    $isStaff = true;
    if ($attemptId <= 0) {
        $reqSt = (int)($_GET['student_id'] ?? 0);
        if ($reqSt > 0) {
            $latest = WrittenCommunication::getLatestForStudent($db, $reqSt);
            $attemptId = $latest ? (int)$latest['id'] : 0;
        }
    }
} else {
    Helper::redirect('/dashboard');
}

$report = $attemptId > 0 ? WrittenCommunication::buildReport($db, $attemptId, $restrictStudentId) : null;
if ($report && $isStaff && !Auth::isSuperAdmin() && $schoolId > 0 && (int)($report['attempt']['school_id'] ?? 0) !== $schoolId) {
    $report = null;
}

$pageTitle = 'Written Communication Report — QuizWiz';
require Helper::view('layouts/header.php');
?>
<style>
.wcr-wrap { max-width: 1120px; margin: 0 auto; padding: 24px 16px 48px; }
.wcr-card { background: var(--surface-1, #fff); border: 1px solid var(--il-border, #E5E7EB); border-radius: 16px; padding: 20px; margin-bottom: 18px; }
.wcr-grid-4 { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.wcr-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.wcr-kpi { padding: 14px; border-radius: 12px; border: 1px solid var(--il-border, #E5E7EB); background: var(--surface-2, #F9FAFB); }
.wcr-badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; }
@media (max-width: 820px) { .wcr-grid-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); } .wcr-grid-2 { grid-template-columns: 1fr; } }
@media print { header, .navbar, .no-print, footer { display: none !important; } .wcr-wrap { padding: 0; max-width: 100%; } .wcr-card { break-inside: avoid; box-shadow: none; } }
</style>

<div class="wcr-wrap">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
        <div>
            <span class="wcr-badge" style="background:#EFF6FF; color:#1E40AF;">✍️ WRITTEN COMMUNICATION ASSESSMENT</span>
            <h1 style="margin:6px 0 2px; font-size:1.55rem;">Written Communication Diagnostic Report</h1>
        </div>
        <div class="no-print" style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="/dashboard" class="btn btn-sm btn-ghost">← Back to Dashboard</a>
            <?php if ($role === 'student'): ?>
                <a href="/written-communication" class="btn btn-sm btn-ghost">✍️ Take / Resume Assessment</a>
            <?php elseif ($isStaff): ?>
                <a href="/written-communication/review" class="btn btn-sm btn-ghost">🧑‍🏫 Teacher Review Queue</a>
            <?php endif; ?>
            <?php if ($report): ?>
                <button type="button" onclick="window.print()" class="btn btn-sm btn-primary">🖨️ Download PDF / Print</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$report): ?>
        <div class="wcr-card" style="text-align:center; padding:40px 20px;">
            <h2>No Written Communication Attempt Found</h2>
            <p class="muted">Complete the 90-minute Written Communication Assessment to generate your personalized report.</p>
            <?php if ($role === 'student'): ?>
                <a href="/written-communication" class="btn btn-primary btn-sm">Start Assessment →</a>
            <?php endif; ?>
        </div>
    <?php else: $att = $report['attempt']; ?>
        <div class="wcr-card">
            <h2 style="margin:0 0 12px; font-size:1.1rem;">1. Student &amp; Assessment Overview</h2>
            <div class="wcr-grid-4" style="margin-bottom:12px;">
                <div class="wcr-kpi"><div class="muted" style="font-size:12px;">Student</div><strong><?= Helper::e($att['student_name']) ?></strong></div>
                <div class="wcr-kpi"><div class="muted" style="font-size:12px;">Date &amp; Status</div><strong><?= Helper::e(substr((string)($att['submitted_at'] ?: $att['created_at']), 0, 10)) ?> · <?= Helper::e(ucwords(str_replace('_', ' ', (string)$att['status']))) ?></strong></div>
                <div class="wcr-kpi"><div class="muted" style="font-size:12px;">Total Score</div><strong style="font-size:1.3rem;"><?= Helper::e((string)$report['overall_score']) ?> / 100</strong></div>
                <div class="wcr-kpi"><div class="muted" style="font-size:12px;">Percentage &amp; Band</div><strong><?= Helper::e((string)$report['overall_percentage']) ?>% · <?= Helper::e($report['overall_band']['band']) ?></strong></div>
            </div>
            <?php if ($att['status'] === 'pending_review'): ?>
                <div style="padding:10px 14px; border-radius:10px; background:#FEF9C3; color:#854D0E; font-size:13px;">
                    <strong>Pending Teacher Review:</strong> Objective questions are scored. Descriptive scores shown below are provisional rubric suggestions until reviewed and approved by a teacher.
                </div>
            <?php elseif (!empty($att['teacher_feedback'])): ?>
                <div style="padding:10px 14px; border-radius:10px; background:#ECFDF5; color:#065F46; font-size:13px;">
                    <strong>Teacher Feedback:</strong> <?= Helper::e($att['teacher_feedback']) ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="wcr-card">
            <h2 style="margin:0 0 8px; font-size:1.1rem;">2. Six-Section Performance Breakdown</h2>
            <div style="position:relative; height:300px; width:100%;"><canvas id="wcChart"></canvas></div>
            <div class="wcr-grid-2" style="margin-top:14px;">
                <div class="wcr-kpi"><strong>⭐ Strongest Section:</strong> <?= Helper::e($report['strongest_section']['label']) ?> (<?= Helper::e((string)$report['strongest_section']['percentage']) ?>%)</div>
                <div class="wcr-kpi"><strong>🎯 Weakest Section:</strong> <?= Helper::e($report['weakest_section']['label']) ?> (<?= Helper::e((string)$report['weakest_section']['percentage']) ?>%)</div>
            </div>
            <details style="margin-top:12px;">
                <summary style="cursor:pointer; font-size:13px; font-weight:600;">Accessible Section Scores Table</summary>
                <table style="width:100%; border-collapse:collapse; margin-top:8px; font-size:13px;">
                    <thead><tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);"><th style="padding:6px;">Section</th><th style="padding:6px;">Score</th><th style="padding:6px;">%</th><th style="padding:6px;">Band</th></tr></thead>
                    <tbody>
                        <?php foreach ($report['sections'] as $sec): ?>
                            <tr style="border-bottom:1px solid var(--il-border,#E5E7EB);">
                                <td style="padding:6px;"><?= Helper::e($sec['label']) ?></td>
                                <td style="padding:6px;"><?= Helper::e((string)$sec['score']) ?> / <?= Helper::e((string)$sec['max_marks']) ?></td>
                                <td style="padding:6px;"><?= Helper::e((string)$sec['percentage']) ?>%</td>
                                <td style="padding:6px;"><span class="wcr-badge" style="background:<?= Helper::e($sec['bg_hex']) ?>; color:<?= Helper::e($sec['text_hex']) ?>;"><?= Helper::e($sec['band']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
        </div>

        <div class="wcr-card">
            <h2 style="margin:0 0 10px; font-size:1.1rem;">3. Descriptive Evaluation &amp; Rubric Breakdown</h2>
            <?php foreach ($report['descriptive_details'] as $dd): ?>
                <div style="padding:14px; border-radius:12px; border:1px solid var(--il-border,#E5E7EB); margin-bottom:12px;">
                    <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-bottom:6px;">
                        <strong><?= Helper::e($dd['section_label']) ?></strong>
                        <span class="wcr-badge" style="background:#EFF6FF; color:#1E40AF;">
                            <?= $dd['final_marks'] !== null ? "Final: {$dd['final_marks']} / {$dd['max_marks']}" : "Suggested: " . ($dd['suggested_marks'] ?? 0) . " / {$dd['max_marks']}" ?>
                        </span>
                    </div>
                    <p class="muted" style="font-size:12.5px; margin:0 0 8px;"><?= Helper::e($dd['prompt']) ?></p>
                    <div style="padding:10px; border-radius:8px; background:var(--surface-2,#F9FAFB); font-size:13px; margin-bottom:8px; white-space:pre-wrap;"><?= Helper::e($dd['student_answer'] ?: '(No response submitted)') ?></div>
                    <?php if (!empty($dd['rubric']['criteria'])): ?>
                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px,1fr)); gap:8px; font-size:12px;">
                            <?php foreach ($dd['rubric']['criteria'] as $cr): ?>
                                <div style="padding:8px; border-radius:8px; border:1px solid var(--il-border,#E5E7EB);">
                                    <strong><?= Helper::e($cr['label']) ?>:</strong> <?= Helper::e((string)$cr['awarded']) ?>/<?= Helper::e((string)$cr['max_marks']) ?><br>
                                    <span class="muted"><?= Helper::e($cr['explanation']) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($dd['evaluator_notes'])): ?>
                        <div style="margin-top:8px; font-size:12.5px;"><strong>Reviewer Note:</strong> <?= Helper::e($dd['evaluator_notes']) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="wcr-grid-2">
            <div class="wcr-card">
                <h2 style="margin:0 0 10px; font-size:1.1rem;">4. Personalized Improvement Plan</h2>
                <?php if (!empty($report['weaknesses'])): ?>
                    <p style="font-size:12.5px; color:#991B1B; margin:0 0 10px;"><strong>Identified Weaknesses:</strong> <?= Helper::e(implode(' · ', $report['weaknesses'])) ?></p>
                <?php endif; ?>
                <?php foreach ($report['improvement_plan'] as $pl): ?>
                    <div style="margin-bottom:10px; padding:10px; border-radius:10px; border:1px solid var(--il-border,#E5E7EB);">
                        <strong><?= Helper::e($pl['label']) ?> (<?= Helper::e((string)$pl['percentage']) ?>% · <?= Helper::e($pl['band']) ?>)</strong>
                        <ul style="margin:6px 0 0 18px; padding:0; font-size:13px;">
                            <?php foreach ($pl['recommendations'] as $r): ?>
                                <li><?= Helper::e($r) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="wcr-card">
                <h2 style="margin:0 0 10px; font-size:1.1rem;">5. Next Recommended Quiz &amp; History</h2>
                <?php $rec = $report['next_recommendation']; ?>
                <div style="padding:12px; border-radius:10px; border:1px solid var(--il-border,#E5E7EB); margin-bottom:14px;">
                    <div class="muted" style="font-size:12px;">Weakest Section: <strong><?= Helper::e($rec['section_label']) ?></strong> · Difficulty: <strong><?= Helper::e($rec['difficulty']) ?></strong></div>
                    <div style="font-weight:700; margin:4px 0;"><?= $rec['quiz_available'] ? Helper::e($rec['quiz_title']) : 'No Matching Published Quiz Available Yet' ?></div>
                    <p style="margin:0 0 8px; font-size:12.5px;"><?= Helper::e($rec['message']) ?></p>
                    <?php if ($rec['quiz_available'] && !empty($rec['start_url'])): ?>
                        <a href="<?= Helper::e($rec['start_url']) ?>" class="btn btn-primary btn-sm no-print">Start Quiz →</a>
                    <?php endif; ?>
                </div>
                <strong style="font-size:13px;">Assessment History</strong>
                <ul style="margin:6px 0 0 18px; padding:0; font-size:12.5px;">
                    <?php foreach ($report['history'] as $h): ?>
                        <li>
                            <a href="/written-communication/report?attempt_id=<?= (int)$h['id'] ?>">Attempt #<?= (int)$h['id'] ?></a> —
                            <?= $h['total_score'] !== null ? Helper::e((string)$h['total_score']) . '/100 (' . Helper::e((string)$h['performance_band']) . ')' : 'Pending Review' ?>
                            (<?= Helper::e(substr((string)($h['submitted_at'] ?: $h['created_at']), 0, 10)) ?>)
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php if ($report): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
(function () {
    const c = document.getElementById('wcChart');
    if (!c || typeof Chart === 'undefined') return;
    const secs = <?= json_encode($report['sections'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    new Chart(c, {
        type: 'bar',
        data: {
            labels: secs.map(s => s.label),
            datasets: [{
                label: 'Section Percentage (%)',
                data: secs.map(s => s.percentage),
                backgroundColor: secs.map(s => s.hex),
                borderRadius: 6
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: { y: { min: 0, max: 100 } },
            plugins: { legend: { display: false } }
        }
    });
})();
</script>
<?php endif; ?>
<?php require Helper::view('layouts/footer.php'); ?>
