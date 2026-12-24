<?php
use App\Auth;
use App\Helper;
use App\QuestionBank;
use App\Batch;
use App\Database;

Auth::requireRole('teacher', 'admin');
$user = Auth::user();
$teacherId = (int)$user['id'];
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : null;

$db = Database::connect();
if (\App\School::isMathAI($schoolId)) {
    $subjects = $db->query("SELECT * FROM subjects WHERE LOWER(name) LIKE '%math%' ORDER BY id ASC")->fetchAll();
} else {
    $subjects = $db->query("SELECT * FROM subjects ORDER BY name ASC")->fetchAll();
}
$batches = Batch::all($teacherId);

$availableQuestions = QuestionBank::list([
    'teacher_user_id' => $teacherId,
    'school_id' => $schoolId,
]);

$isAdmin = Auth::role() === 'admin';
$editing = !empty($_GET['edit']) ? \App\AcademicAssessment::find((int)$_GET['edit']) : null;
if ($editing && (!$isAdmin && (int)($editing['teacher_user_id'] ?? 0) !== $teacherId || (Auth::isSchoolAdmin() && (int)($editing['school_id'] ?? 0) !== (int)$schoolId))) {
    $editing = null;
}
$selectedQIds = ($editing && !empty($editing['questions'])) ? array_map('intval', array_column($editing['questions'], 'id')) : [];
$backUrl = $isAdmin ? '/school/assessments' : '/teacher/assessments';

$pageTitle = ($editing ? 'Edit Assessment' : 'Create New Assessment') . ' — Teacher Hub';
require \App\Helper::view('layouts/header.php');
?>
<div class="admin-shell">
    <?php require \App\Helper::view('teacher/_sidebar.php'); ?>
    <div>
        <div class="dashboard-header">
            <div>
                <a href="<?= $backUrl ?>" class="btn btn-sm btn-outline-secondary" style="margin-bottom:6px;">← Back to Assessments</a>
                <h1 style="margin:0;"><?= $editing ? 'Edit Assessment / Exam' : 'Create Assessment / Exam' ?></h1>
                <p class="muted">Assemble homework or tests by selecting questions from your question bank.</p>
            </div>
        </div>

        <form method="post" action="/teacher/assessment-save-handler.php">
            <input type="hidden" name="action" value="<?= $editing ? 'update' : 'create' ?>">
            <?php if ($editing): ?>
                <input type="hidden" name="assessment_id" value="<?= (int)$editing['id'] ?>">
            <?php endif; ?>
            <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">

            <div class="grid grid-2" style="align-items:start; gap:1.5rem;">
                <!-- LEFT: ASSESSMENT DETAILS -->
                <div class="card" style="padding:1.5rem;">
                    <h3 style="margin-top:0; font-size:1.0625rem; margin-bottom:1rem;">1. Assessment Configuration</h3>

                    <div style="margin-bottom:0.875rem;">
                        <label class="form-label">Assessment Title *</label>
                        <input type="text" name="title" class="form-control" required value="<?= Helper::e($editing['title'] ?? '') ?>" placeholder="e.g. Unit 3 Test: Linear Equations or Weekly Homework 4">
                    </div>

                    <div class="grid grid-2" style="margin-bottom:0.875rem;">
                        <div>
                            <label class="form-label">Assessment Type *</label>
                            <?php $curType = $editing['assessment_type'] ?? 'homework'; ?>
                            <select name="assessment_type" class="form-control" required>
                                <option value="homework" <?= $curType === 'homework' ? 'selected' : '' ?>>Homework Assignment</option>
                                <option value="unit_test" <?= $curType === 'unit_test' ? 'selected' : '' ?>>Unit Test</option>
                                <option value="mid_term" <?= $curType === 'mid_term' ? 'selected' : '' ?>>Mid-Term Examination</option>
                                <option value="final_term" <?= $curType === 'final_term' ? 'selected' : '' ?>>Final-Term Examination</option>
                                <option value="practice_quiz" <?= $curType === 'practice_quiz' ? 'selected' : '' ?>>Practice Quiz</option>
                            </select>
                        </div>
                        <div>
                            <label class="form-label">Subject *</label>
                            <?php $curSubject = (int)($editing['subject_id'] ?? 0); ?>
                            <select name="subject_id" class="form-control" required>
                                <?php foreach ($subjects as $s): ?>
                                    <option value="<?= (int)$s['id'] ?>" <?= $curSubject === (int)$s['id'] ? 'selected' : '' ?>><?= Helper::e($s['icon'] ?? '📚') ?> <?= Helper::e($s['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-2" style="margin-bottom:14px;">
                        <div>
                            <label class="form-label">Assign to Batch</label>
                            <?php $curBatch = (int)($editing['batch_id'] ?? 0); ?>
                            <select name="batch_id" class="form-control">
                                <option value="">All Students (Global in School)</option>
                                <?php foreach ($batches as $b): ?>
                                    <option value="<?= (int)$b['id'] ?>" <?= $curBatch === (int)$b['id'] ? 'selected' : '' ?>><?= Helper::e($b['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="form-label">Duration (Minutes, 0 = Untimed)</label>
                            <input type="number" name="duration_minutes" class="form-control" value="<?= (int)($editing['duration_minutes'] ?? 45) ?>" min="0">
                        </div>
                        <div>
                            <label class="form-label">Per-Question Timer (Seconds, 0 = Off)</label>
                            <input type="number" name="per_question_seconds" class="form-control" value="<?= (int)($editing['per_question_seconds'] ?? 0) ?>" min="0" placeholder="e.g. 30 or 60">
                        </div>
                    </div>

                    <div class="grid grid-2" style="margin-bottom:14px;">
                        <div>
                            <label class="form-label">Start Date & Time</label>
                            <input type="datetime-local" name="start_date" class="form-control" value="<?= !empty($editing['start_date']) ? date('Y-m-d\TH:i', strtotime($editing['start_date'])) : date('Y-m-d\TH:i') ?>">
                        </div>
                        <div>
                            <label class="form-label">Due Date & Time *</label>
                            <input type="datetime-local" name="due_date" class="form-control" value="<?= !empty($editing['due_date']) ? date('Y-m-d\TH:i', strtotime($editing['due_date'])) : date('Y-m-d\TH:i', strtotime('+7 days')) ?>" required>
                        </div>
                    </div>

                    <div class="grid grid-2" style="margin-bottom:14px;">
                        <div>
                            <label class="form-label">Total Marks</label>
                            <input type="number" step="0.5" name="total_marks" id="inputTotalMarks" class="form-control" value="<?= (float)($editing['total_marks'] ?? 20) ?>" required>
                        </div>
                        <div>
                            <label class="form-label">Passing Marks</label>
                            <input type="number" step="0.5" name="passing_marks" class="form-control" value="<?= (float)($editing['passing_marks'] ?? 8) ?>" required>
                        </div>
                    </div>

                    <div>
                        <label class="form-label">Instructions for Students</label>
                        <textarea name="instructions" class="form-control" rows="3" placeholder="Enter guidelines: e.g. Attempt all questions, no calculators allowed, write rough work clearly..."><?= Helper::e($editing['instructions'] ?? '') ?></textarea>
                    </div>
                </div>

                <!-- RIGHT: QUESTION SELECTOR -->
                <div class="card" style="padding:24px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; flex-wrap:wrap; gap:8px;">
                        <h3 style="margin:0; font-size:17px;">2. Pick Questions (<span id="selectedCount"><?= count($selectedQIds) ?></span> selected)</h3>
                        <div style="display:flex; gap:8px;">
                            <button type="button" class="btn btn-xs btn-primary" onclick="openMathAIGeneratorModal()" style="background:linear-gradient(135deg, #4F46E5 0%, #7C3AED 100%); border:none; font-weight:700;">
                                ✨ Math.AI Generator
                            </button>
                            <a href="/teacher/questions" target="_blank" class="btn btn-xs btn-outline-primary">+ Add New Question</a>
                        </div>
                    </div>

                    <p class="muted" style="font-size:13px; margin:0 0 14px;">Check the questions below to include in this assessment:</p>

                    <?php if (empty($availableQuestions)): ?>
                        <div style="padding:32px 16px; text-align:center; color:var(--il-muted); background:var(--surface-0); border-radius:12px;">
                            No questions found in your Question Bank.
                            <br><a href="/teacher/questions" class="btn btn-primary btn-sm mt-2">Open Question Bank →</a>
                        </div>
                    <?php else: ?>
                        <div style="max-height:540px; overflow-y:auto; padding-right:6px; display:flex; flex-direction:column; gap:10px;">
                            <?php foreach ($availableQuestions as $q): ?>
                                <label style="display:flex; gap:12px; align-items:flex-start; padding:12px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:10px; cursor:pointer;">
                                    <input type="checkbox" name="question_ids[]" value="<?= (int)$q['id'] ?>" data-marks="<?= (float)$q['marks'] ?>" <?= in_array((int)$q['id'], $selectedQIds, true) ? 'checked' : '' ?> onchange="updateSelectedQuestions()" style="margin-top:4px; width:18px; height:18px;">
                                    <div style="flex:1;">
                                        <div style="display:flex; gap:6px; align-items:center; margin-bottom:4px; flex-wrap:wrap;">
                                            <span class="badge" style="font-size:10px;"><?= Helper::e($q['subject_name'] ?? 'General') ?></span>
                                            <span class="badge badge-<?= $q['difficulty'] === 'easy' ? 'success' : 'primary' ?>" style="font-size:10px;"><?= ucfirst(Helper::e($q['difficulty'])) ?></span>
                                            <span class="badge" style="background:#FEF3C7; color:#92400E; font-size:10px; font-weight:700;"><?= (float)$q['marks'] ?>m</span>
                                            <span class="muted" style="font-size:11px;"><?= Helper::e($q['question_type']) ?></span>
                                        </div>
                                        <div style="font-size:13px; font-weight:600; color:var(--il-text); line-height:1.4;">
                                            <?= Helper::e(mb_strimwidth($q['question_text'], 0, 140, '...')) ?>
                                        </div>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div style="margin-top:20px; border-top:1px solid var(--il-border); padding-top:16px; display:flex; justify-content:flex-end; gap:10px;">
                        <a href="<?= $backUrl ?>" class="btn btn-secondary">Cancel</a>
                        <button type="submit" class="btn btn-primary"><?= $editing ? 'Save Changes' : 'Publish Assessment' ?></button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Math.AI Generator Modal -->
<div id="mathAIGenModal" style="display:none; position:fixed; top:0; left:0; width:100vw; height:100vh; background:rgba(0,0,0,0.5); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div style="background:#fff; width:100%; max-width:540px; border-radius:14px; padding:24px; box-shadow:0 12px 36px rgba(0,0,0,0.2);">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
            <h3 style="margin:0; font-size:18px; color:#1E293B;">✨ Math.AI Question &amp; Rubric Generator</h3>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="closeMathAIGeneratorModal()">✕</button>
        </div>
        <p class="muted" style="font-size:13px; margin:0 0 16px;">Generates balanced curriculum problems with complete step-by-step marking rubrics and auto-adds them to your question bank.</p>

        <div style="margin-bottom:12px;">
            <label class="form-label" style="font-size:12px; font-weight:600;">Math Topic / Chapter *</label>
            <input type="text" id="aiTopic" class="form-control" placeholder="e.g. Linear Equations in One Variable, Trigonometry, Quadratic Equations" value="Linear Equations">
        </div>

        <div class="grid grid-2" style="margin-bottom:12px;">
            <div>
                <label class="form-label" style="font-size:12px; font-weight:600;">Target Class / Grade</label>
                <select id="aiGrade" class="form-control">
                    <option value="6">Class 6</option>
                    <option value="7">Class 7</option>
                    <option value="8" selected>Class 8</option>
                    <option value="9">Class 9</option>
                    <option value="10">Class 10</option>
                    <option value="11">Class 11</option>
                    <option value="12">Class 12</option>
                </select>
            </div>
            <div>
                <label class="form-label" style="font-size:12px; font-weight:600;">Number of Questions</label>
                <input type="number" id="aiCount" class="form-control" value="3" min="1" max="10">
            </div>
        </div>

        <div style="margin-bottom:18px;">
            <label class="form-label" style="font-size:12px; font-weight:600;">Difficulty</label>
            <select id="aiDifficulty" class="form-control">
                <option value="easy">Easy (Foundational)</option>
                <option value="medium" selected>Medium (Standard Board Exam)</option>
                <option value="hard">Hard (Advanced / HOTS)</option>
            </select>
        </div>

        <div style="display:flex; justify-content:flex-end; gap:10px;">
            <button type="button" class="btn btn-secondary" onclick="closeMathAIGeneratorModal()">Cancel</button>
            <button type="button" id="btnRunMathAIGen" class="btn btn-primary" onclick="submitMathAIGenerator()" style="background:linear-gradient(135deg, #4F46E5 0%, #7C3AED 100%); border:none; font-weight:700;">
                🚀 Generate &amp; Add to Bank
            </button>
        </div>
    </div>
</div>

<script>
function openMathAIGeneratorModal() {
    document.getElementById('mathAIGenModal').style.display = 'flex';
}
function closeMathAIGeneratorModal() {
    document.getElementById('mathAIGenModal').style.display = 'none';
}
function submitMathAIGenerator() {
    const btn = document.getElementById('btnRunMathAIGen');
    const oldText = btn.innerText;
    btn.disabled = true;
    btn.innerText = '⏳ Generating with Math.AI...';

    const subjSelect = document.querySelector('select[name="subject_id"]');
    const subjectId = subjSelect ? subjSelect.value : 1;

    const fd = new FormData();
    fd.append('action', 'generate_questions');
    fd.append('topic', document.getElementById('aiTopic').value.trim());
    fd.append('grade', document.getElementById('aiGrade').value);
    fd.append('count', document.getElementById('aiCount').value);
    fd.append('difficulty', document.getElementById('aiDifficulty').value);
    fd.append('subject_id', subjectId);
    fd.append('auto_save', '1');

    fetch('/teacher/math-ai-grade-handler.php', {
        method: 'POST',
        body: fd
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerText = oldText;
        if (data.success) {
            alert('✓ Math.AI generated and added ' + data.questions.length + ' questions with full step rubrics to your Question Bank!\nPage will reload so you can select them.');
            location.reload();
        } else {
            alert('❌ Generation failed: ' + (data.error || 'Server error.'));
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerText = oldText;
        alert('Network error while generating questions.');
    });
}

function updateSelectedQuestions() {
    const checks = document.querySelectorAll('input[name="question_ids[]"]:checked');
    document.getElementById('selectedCount').textContent = checks.length;
    let totalMarks = 0;
    checks.forEach(c => {
        totalMarks += parseFloat(c.dataset.marks || 1);
    });
    if (totalMarks > 0) {
        document.getElementById('inputTotalMarks').value = totalMarks;
    }
}
</script>

<?php require \App\Helper::view('layouts/footer.php'); ?>
