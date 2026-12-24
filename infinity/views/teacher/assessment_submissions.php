<?php
use App\Auth;
use App\Helper;
use App\AcademicAssessment;
use App\Database;

$teacher = Auth::requireTeacher();
$assessmentId = (int)($_GET['id'] ?? 0);
$assessment = AcademicAssessment::find($assessmentId);

if (!$assessment) {
    http_response_code(404);
    exit('Assessment not found');
}
if ((int)($assessment['teacher_user_id'] ?? 0) !== (int)Auth::id() && !(Auth::isSuperAdmin() || (Auth::isSchoolAdmin() && (int)($assessment['school_id'] ?? 0) === (int)Auth::schoolId()))) {
    http_response_code(403);
    exit('Forbidden');
}

$submissions = AcademicAssessment::getSubmissions($assessmentId);

// Handle CSV Gradebook Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Gradebook_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $assessment['title']) . '.csv');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Student Name', 'Email', 'Class', 'Score Obtained', 'Total Marks', 'Status', 'Submitted At', 'Teacher Feedback']);
    foreach ($submissions as $s) {
        fputcsv($out, [
            $s['student_name'] ?: 'Student',
            $s['student_email'] ?? '',
            $s['current_class'] ?? '',
            $s['score_obtained'] !== null ? $s['score_obtained'] : 'N/A',
            $assessment['total_marks'],
            $s['status'] ?? ($s['is_evaluated'] ? 'evaluated' : 'submitted'),
            $s['submitted_at'] ?? '',
            $s['teacher_feedback'] ?? ''
        ]);
    }
    fclose($out);
    exit;
}

// Handle manual evaluation submission if posted
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'grade_submission') {
    if (!\App\Session::verifyCsrf($_POST['csrf'] ?? null)) {
        http_response_code(403);
        exit('Invalid security token.');
    }
    $submissionId = (int)($_POST['submission_id'] ?? 0);
    $score = (float)($_POST['score_obtained'] ?? 0);
    $feedback = trim($_POST['teacher_feedback'] ?? '');

    $db = Database::connect();
    $stmt = $db->prepare("
        UPDATE assessment_submissions
        SET score_obtained = ?,
            teacher_feedback = ?,
            is_evaluated = 1,
            evaluated_by = ?,
            evaluated_at = NOW(),
            status = 'evaluated'
        WHERE id = ? AND assessment_id = ?
    ");
    $stmt->execute([$score, $feedback, (int)Auth::id(), $submissionId, $assessmentId]);
    header("Location: /teacher/assessment/submissions?id={$assessmentId}&saved=1");
    exit;
}

$pageTitle = 'Submissions: ' . $assessment['title'] . ' — Infinity Learning';
require \App\Helper::view('layouts/header.php');
?>
<div class="admin-shell">
    <?php require \App\Helper::view('teacher/_sidebar.php'); ?>
    <main class="admin-main">
        <div class="dashboard-header" style="flex-wrap:wrap; gap:16px;">
            <div>
                <a href="/teacher/assessments" class="back-link">← All Assessments</a>
                <h1 style="margin:4px 0 0; font-size:24px;">📝 Submissions: <?= Helper::e($assessment['title']) ?></h1>
                <p style="color:var(--il-muted); font-size:14px; margin:4px 0 0;">
                    Type: <strong style="text-transform:capitalize;"><?= Helper::e(str_replace('_', ' ', $assessment['assessment_type'] ?? '')) ?></strong> · Total Marks: <strong><?= (float)$assessment['total_marks'] ?></strong> · <?= count($submissions) ?> Submissions
                </p>
            </div>
            <?php if (!empty($submissions)): ?>
                <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <a href="/teacher/assessment/submissions?id=<?= (int)$assessmentId ?>&export=csv" class="btn btn-sm btn-outline-secondary" style="display:inline-flex; align-items:center; gap:6px; font-weight:600;">
                        <span>📥</span> Export CSV Gradebook
                    </a>
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="showClassMastery(<?= (int)$assessmentId ?>)" style="display:inline-flex; align-items:center; gap:6px; font-weight:700;">
                        <span>📊</span> Math.AI Class Insights
                    </button>
                    <button type="button" class="btn btn-sm btn-primary" onclick="batchGradeWithMathAI(<?= (int)$assessmentId ?>)" id="btnBatchMathAI" style="background:linear-gradient(135deg, #4F46E5 0%, #7C3AED 100%); border:none; display:inline-flex; align-items:center; gap:6px; padding:8px 16px; font-weight:700;">
                        <span>🤖</span> Grade All with Math.AI
                    </button>
                </div>
            <?php endif; ?>
        </div>

        <!-- Math.AI Class Mastery Modal -->
        <div id="masteryModal" style="display:none; margin-bottom:20px; background:#F8FAFC; border:1.5px solid #CBD5E1; padding:20px; border-radius:12px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                <h3 style="margin:0; font-size:17px; color:#1E293B;">📊 Math.AI Class Mastery &amp; Diagnostics</h3>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="document.getElementById('masteryModal').style.display='none'">✕ Close</button>
            </div>
            <div id="masteryContent" style="font-size:14px; color:#334155; line-height:1.6;">
                ⏳ Loading class diagnostics...
            </div>
        </div>

        <?php if (!empty($_GET['saved'])): ?>
            <div class="card mb-4" style="background:#DCFCE7; border-color:#86EFAC; color:#166534; padding:12px 16px; border-radius:10px;">
                ✅ <strong>Score and feedback saved successfully!</strong>
            </div>
        <?php endif; ?>

        <?php if (empty($submissions)): ?>
            <div class="card text-center py-5">
                <span style="font-size:42px;">⏳</span>
                <h3 style="margin:12px 0 6px;">No submissions yet</h3>
                <p class="muted" style="margin:0; font-size:14px;">Students have not submitted their attempts for this assessment yet.</p>
            </div>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:20px;">
                <?php foreach ($submissions as $idx => $sub):
                    $rawJson = !empty($sub['answers_json']) ? json_decode($sub['answers_json'], true) : [];
                    $answers = isset($rawJson['answers']) && is_array($rawJson['answers']) ? $rawJson['answers'] : (is_array($rawJson) ? $rawJson : []);
                    $attachments = isset($rawJson['attachments']) && is_array($rawJson['attachments']) ? $rawJson['attachments'] : [];
                    $questions = $assessment['questions'] ?? [];
                ?>
                    <div class="card" style="padding:24px; border-left: 4px solid <?= $sub['is_evaluated'] ? '#10b981' : '#f59e0b' ?>;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                            <div>
                                <h3 style="margin:0 0 4px; font-size:18px;">
                                    <?= Helper::e($sub['student_name'] ?: 'Student') ?>
                                    <?php if (!empty($sub['current_class'])): ?>
                                        <span class="pill" style="font-size:12px; margin-left:6px;">Class <?= Helper::e($sub['current_class']) ?></span>
                                    <?php endif; ?>
                                </h3>
                                <div class="muted" style="font-size:13px;">
                                    Submitted: <?= date('d M Y, H:i', strtotime($sub['submitted_at'])) ?>
                                    · Email: <?= Helper::e($sub['student_email']) ?>
                                </div>
                            </div>
                            <div style="text-align:right;">
                                <div style="font-size:20px; font-weight:800; color:<?= $sub['is_evaluated'] ? '#10b981' : '#f59e0b' ?>;">
                                    <?= $sub['score_obtained'] !== null ? (float)$sub['score_obtained'] . ' / ' . (float)$assessment['total_marks'] : 'Pending Grade' ?>
                                </div>
                                <span class="badge <?= $sub['is_evaluated'] ? 'badge-success' : 'badge-warning' ?>" style="font-size:11px;">
                                    <?= $sub['is_evaluated'] ? 'Evaluated' : 'Needs Review' ?>
                                </span>
                            </div>
                        </div>

                        <!-- Toggle Student Responses Accordion -->
                        <details style="margin-top:16px; background:var(--surface-2); padding:12px 16px; border-radius:10px;">
                            <summary style="font-weight:600; cursor:pointer; color:var(--primary); outline:none;">
                                👁️ View Student Answers (<?= count($questions) ?> Questions)
                            </summary>
                            <div style="display:flex; flex-direction:column; gap:14px; margin-top:14px;">
                                <?php foreach ($questions as $qIdx => $q): 
                                    $qId = (string)($q['id'] ?? '');
                                    $ans = $answers[$qId] ?? '—';
                                ?>
                                    <div style="background:var(--surface); padding:12px; border-radius:8px; border:1px solid var(--border);">
                                        <div style="font-weight:600; font-size:14px; margin-bottom:6px;">
                                            Q<?= $qIdx + 1 ?>: <?= Helper::e($q['question_text']) ?>
                                            <span class="muted" style="font-weight:normal; font-size:12px;">(<?= (float)($q['marks'] ?? 1) ?> Marks)</span>
                                        </div>
                                        <div style="font-size:13px; color:var(--text); background:var(--surface-2); padding:8px 12px; border-radius:6px; margin-top:4px;">
                                            <strong>Student Response:</strong> <?= nl2br(Helper::e((string)$ans)) ?>
                                        </div>
                                        <?php if (!empty($attachments[$qId])): ?>
                                            <div style="margin-top:6px; padding:6px 10px; background:#F0FDF4; border:1px solid #BBF7D0; border-radius:6px; font-size:12.5px;">
                                                📷 <strong>Attached Paper Working:</strong>
                                                <a href="<?= Helper::e($attachments[$qId]) ?>" target="_blank" style="color:#166534; font-weight:700; text-decoration:underline; margin-left:4px;">
                                                    View Uploaded Working Sheet ↗
                                                </a>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($q['correct_answer'])): ?>
                                            <div class="muted" style="font-size:12px; margin-top:4px;">
                                                <em>Model Answer / Key:</em> <?= Helper::e($q['correct_answer']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </details>

                        <!-- Grading / Feedback Form -->
                        <form method="POST" id="formSub_<?= (int)$sub['id'] ?>" style="margin-top:16px; padding-top:16px; border-top:1px solid var(--border); display:flex; gap:16px; align-items:flex-end; flex-wrap:wrap;">
                            <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="grade_submission">
                            <input type="hidden" name="submission_id" value="<?= (int)$sub['id'] ?>">

                            <div class="form-group" style="width:140px;">
                                <label class="form-label" style="font-weight:600; font-size:12px; display:block; margin-bottom:4px;">Score (Max <?= (float)$assessment['total_marks'] ?>)</label>
                                <input type="number" step="0.5" min="0" max="<?= (float)$assessment['total_marks'] ?>" id="score_<?= (int)$sub['id'] ?>" name="score_obtained" class="input" value="<?= $sub['score_obtained'] !== null ? (float)$sub['score_obtained'] : '' ?>" required>
                            </div>

                            <div class="form-group" style="flex:1; min-width:240px;">
                                <label class="form-label" style="font-weight:600; font-size:12px; display:block; margin-bottom:4px;">Teacher Feedback / Remarks</label>
                                <input type="text" name="teacher_feedback" id="feedback_<?= (int)$sub['id'] ?>" class="input" placeholder="e.g. Good derivation in section B. Pay attention to unit conversions." value="<?= Helper::e($sub['teacher_feedback'] ?? '') ?>">
                            </div>

                            <div style="display:flex; gap:8px;">
                                <button type="button" class="btn btn-sm" onclick="runSingleMathAI(<?= (int)$assessmentId ?>, <?= (int)$sub['id'] ?>)" id="btnMathAI_<?= (int)$sub['id'] ?>" style="background:#EEF2FF; color:#4338CA; border:1px solid #C7D2FE; font-weight:700; padding:9px 14px;" title="Evaluate multi-step mathematical workings">
                                    🤖 Auto-Grade (Math.AI)
                                </button>
                                <button type="submit" class="btn btn-primary btn-sm" style="padding:10px 18px; font-weight:600;">
                                    💾 Save Grade
                                </button>
                            </div>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>
</div>

<script>
function runSingleMathAI(assessmentId, submissionId) {
    const btn = document.getElementById('btnMathAI_' + submissionId);
    const oldText = btn.innerText;
    btn.disabled = true;
    btn.innerText = '⏳ Math.AI Evaluating...';

    const formData = new FormData();
    formData.append('action', 'evaluate_submission');
    formData.append('assessment_id', assessmentId);
    formData.append('submission_id', submissionId);

    fetch('/teacher/math-ai-grade-handler.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerText = oldText;
        if (data.success && data.evaluation) {
            const ev = data.evaluation;
            const scoreInput = document.getElementById('score_' + submissionId);
            const feedbackInput = document.getElementById('feedback_' + submissionId);
            if (scoreInput) scoreInput.value = ev.total_score;
            if (feedbackInput) feedbackInput.value = '🤖 Math.AI: ' + ev.summary_feedback;
            alert('✓ Math.AI evaluated steps! Awarded ' + ev.total_score + ' / ' + ev.max_total + ' marks.\nReview the proposed score and click "Save Grade".');
        } else {
            alert('❌ Evaluation failed: ' + (data.error || 'Server error.'));
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerText = oldText;
        alert('Network or server error communicating with Math.AI.');
    });
}

function batchGradeWithMathAI(assessmentId) {
    if (!confirm('Run Math.AI across all pending student submissions for this assessment?')) {
        return;
    }
    const btn = document.getElementById('btnBatchMathAI');
    const oldText = btn.innerText;
    btn.disabled = true;
    btn.innerText = '⏳ Math.AI Batch Grading...';

    const formData = new FormData();
    formData.append('action', 'batch_grade_all');
    formData.append('assessment_id', assessmentId);

    fetch('/teacher/math-ai-grade-handler.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerText = oldText;
        if (data.success) {
            alert('✓ ' + data.message);
            location.reload();
        } else {
            alert('❌ ' + (data.error || 'Failed to complete batch evaluation.'));
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerText = oldText;
        alert('Network error while batch grading.');
    });
}

function showClassMastery(assessmentId) {
    const modal = document.getElementById('masteryModal');
    const content = document.getElementById('masteryContent');
    modal.style.display = 'block';
    content.innerHTML = '⏳ Computing class mastery scores with Math.AI...';

    const formData = new FormData();
    formData.append('action', 'get_class_mastery');
    formData.append('assessment_id', assessmentId);

    fetch('/teacher/math-ai-grade-handler.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(d => {
        if (d.success && d.analytics) {
            const a = d.analytics;
            let html = '<div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:12px; margin-bottom:14px;">';
            html += '<div style="background:#fff; padding:12px; border-radius:8px; border:1px solid #E2E8F0;"><strong>Mastery Level</strong><div style="font-size:18px; color:#4F46E5; font-weight:800; margin-top:2px;">' + a.mastery_level + '</div></div>';
            html += '<div style="background:#fff; padding:12px; border-radius:8px; border:1px solid #E2E8F0;"><strong>Class Average</strong><div style="font-size:18px; color:#059669; font-weight:800; margin-top:2px;">' + a.average_score + ' / ' + a.max_marks + '</div></div>';
            html += '<div style="background:#fff; padding:12px; border-radius:8px; border:1px solid #E2E8F0;"><strong>Passing Rate</strong><div style="font-size:18px; color:#D97706; font-weight:800; margin-top:2px;">' + a.pass_rate + '%</div></div>';
            html += '</div>';
            html += '<div style="background:#fff; padding:14px; border-radius:8px; border:1px solid #E2E8F0;"><strong style="display:block; margin-bottom:6px;">Diagnostic Observations:</strong><ul style="margin:0; padding-left:20px;">';
            a.diagnostic_insights.forEach(it => { html += '<li>' + it + '</li>'; });
            html += '</ul></div>';
            content.innerHTML = html;
        } else {
            content.innerHTML = '❌ Failed to load diagnostics: ' + (d.error || 'Server error.');
        }
    })
    .catch(err => {
        content.innerHTML = '❌ Network error fetching class diagnostics.';
    });
}
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>
