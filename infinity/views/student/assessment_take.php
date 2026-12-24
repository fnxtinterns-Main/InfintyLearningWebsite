<?php
use App\Auth;
use App\Helper;
use App\AcademicAssessment;
use App\Database;

Auth::requireRole('student');
$user = Auth::user();
$studentId = (int)$user['id'];

$assessmentId = (int)($_GET['id'] ?? 0);
$assessment = AcademicAssessment::find($assessmentId);
$db = Database::connect();
if (!$assessment || ($assessment['status'] ?? '') !== 'published') {
    Helper::redirect('/student/assessments');
}
if (!empty($assessment['school_id']) && (int)$assessment['school_id'] !== (int)($user['school_id'] ?? 0)) {
    Helper::redirect('/student/assessments');
}
if (!empty($assessment['batch_id'])) {
    $bChk = $db->prepare("SELECT 1 FROM batch_students WHERE batch_id = ? AND student_user_id = ? LIMIT 1");
    $bChk->execute([(int)$assessment['batch_id'], $studentId]);
    if (!$bChk->fetch()) {
        Helper::redirect('/student/assessments');
    }
}
if (!empty($assessment['course_id'])) {
    $cStmt = $db->prepare("SELECT fee, quiz_live_at FROM aiverse_courses WHERE id = ? LIMIT 1");
    $cStmt->execute([(int)$assessment['course_id']]);
    $cRow = $cStmt->fetch();
    if ($cRow && (float)$cRow['fee'] > 0 && !empty($cRow['quiz_live_at']) && strtotime($cRow['quiz_live_at']) > time()) {
        \App\Session::flash('error', '🔒 This quiz will go live on ' . date('d M Y, h:i A', strtotime($cRow['quiz_live_at'])) . '.');
        Helper::redirect('/dashboard');
    }
    $enStmt = $db->prepare("SELECT batch_slot FROM aiverse_enrollments WHERE student_user_id = ? AND course_id = ? AND status != 'cancelled' LIMIT 1");
    $enStmt->execute([$studentId, (int)$assessment['course_id']]);
    $enRow = $enStmt->fetch();
    if (!$enRow) {
        \App\Session::flash('error', 'You are not enrolled in this course.');
        Helper::redirect('/dashboard');
    }
    $subGraceChk = $db->prepare("SELECT status FROM assessment_submissions WHERE assessment_id = ? AND student_user_id = ? LIMIT 1");
    $subGraceChk->execute([$assessmentId, $studentId]);
    $subStatus = (string)($subGraceChk->fetchColumn() ?: '');
    $grace = ($subStatus === 'in_progress') ? 300 : 0;
    if ($subStatus !== 'submitted' && $subStatus !== 'evaluated' && !\App\Aiverse::isWithinSlot($enRow['batch_slot'] ?? null, null, $grace)) {
        $slotLabel = !empty($enRow['batch_slot']) ? explode(' (Batch', (string)$enRow['batch_slot'])[0] : 'your allotted slot';
        \App\Session::flash('error', '🕒 You can only play during your allotted time slot (' . $slotLabel . '). Request a slot change from Admin if needed.');
        Helper::redirect('/dashboard');
    }
}

$questions = $assessment['questions'] ?? [];
if (!empty($assessment['course_id']) && count($questions) > 1) {
    usort($questions, static function ($a, $b) use ($studentId, $assessmentId) {
        return crc32($studentId . ':' . $assessmentId . ':' . ($a['id'] ?? '')) <=> crc32($studentId . ':' . $assessmentId . ':' . ($b['id'] ?? ''));
    });
}

$subStmt = $db->prepare("SELECT * FROM assessment_submissions WHERE assessment_id = ? AND student_user_id = ? LIMIT 1");
$subStmt->execute([$assessmentId, $studentId]);
$existingSub = $subStmt->fetch();

// Check if student has officially submitted or is just entering the room
$isSubmitted = $existingSub && in_array($existingSub['status'], ['submitted', 'evaluated', 'late'], true);
$showInstructions = (!$isSubmitted && !$existingSub && empty($_GET['start']));

// Record exam start timestamp only after student clicks Start Test (or resumes existing in_progress attempt)
if (!$isSubmitted && !$showInstructions && !empty($assessment['duration_minutes'])) {
    if (!$existingSub) {
        $uuid = \App\Auth::uuid();
        $insStmt = $db->prepare("
            INSERT INTO assessment_submissions (uuid, assessment_id, student_user_id, status, started_at)
            VALUES (?, ?, ?, 'in_progress', NOW())
            ON DUPLICATE KEY UPDATE started_at = COALESCE(started_at, NOW())
        ");
        $insStmt->execute([$uuid, $assessmentId, $studentId]);
        $subStmt->execute([$assessmentId, $studentId]);
        $existingSub = $subStmt->fetch();
    } elseif (empty($existingSub['started_at'])) {
        $db->prepare("UPDATE assessment_submissions SET started_at = NOW() WHERE id = ?")->execute([$existingSub['id']]);
        $existingSub['started_at'] = date('Y-m-d H:i:s');
    }
}

// Calculate remaining server-side seconds (capped by allotted QuizWiz slot end if applicable)
$remainingSeconds = 0;
$hasCountdown = !empty($assessment['duration_minutes']);
if (!$isSubmitted && $hasCountdown && !empty($existingSub['started_at'])) {
    $elapsed = time() - strtotime($existingSub['started_at']);
    $totalAllowed = ((int)$assessment['duration_minutes']) * 60;
    $remainingSeconds = max(0, $totalAllowed - $elapsed);
} elseif ($hasCountdown) {
    $remainingSeconds = ((int)$assessment['duration_minutes']) * 60;
}
if (!$isSubmitted && !empty($enRow['batch_slot'])) {
    $slotLeft = \App\Aiverse::slotRemainingSeconds($enRow['batch_slot']);
    if ($slotLeft !== null) {
        $remainingSeconds = $hasCountdown ? min($remainingSeconds, $slotLeft) : $slotLeft;
        $hasCountdown = true;
    }
}

$pageTitle = Helper::e($assessment['title']) . ' — Examination Room';
require \App\Helper::view('layouts/header.php');
?>
<section class="section-sm">
    <div class="container-narrow">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; flex-wrap:wrap; gap:14px;">
            <div>
                <a href="/student/assessments" class="btn btn-sm btn-outline-secondary" style="margin-bottom:6px;">← Back to Assessments</a>
                <h1 style="margin:0; font-size:24px;"><?= Helper::e($assessment['title']) ?></h1>
                <div class="muted" style="font-size:13px; margin-top:2px;">
                    Subject: <strong><?= Helper::e($assessment['subject_name'] ?? 'General') ?></strong> •
                    Total Marks: <strong><?= (float)$assessment['total_marks'] ?> pts</strong> •
                    Questions: <strong><?= count($questions) ?></strong>
                </div>
            </div>

            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <?php if ($hasCountdown && !$isSubmitted && !$showInstructions): ?>
                    <div style="background:#1E293B; color:#fff; padding:10px 18px; border-radius:12px; font-family:'JetBrains Mono', monospace; font-size:18px; font-weight:700; display:flex; align-items:center; gap:8px;">
                        ⏱️ <span id="assessmentCountdown">--:--</span>
                    </div>
                <?php endif; ?>
                <?php if (!$isSubmitted && !$showInstructions): ?>
                    <button type="submit" form="assessmentForm" id="submitBtn" class="btn btn-primary">
                        Submit Final Answers 📤
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($isSubmitted): ?>
            <?php
                $hideUntilNextDay = !empty($assessment['course_id']) && !empty($existingSub['submitted_at'])
                    && date('Y-m-d', strtotime($existingSub['submitted_at'])) >= date('Y-m-d');
            ?>
            <div class="card" style="padding:32px; text-align:center;">
                <div style="font-size:42px; margin-bottom:8px;">✅</div>
                <h2><?= $hideUntilNextDay ? 'Answers Saved Successfully' : 'You have already submitted this assessment' ?></h2>
                <p class="muted">Submitted on <?= date('d M Y, H:i', strtotime($existingSub['submitted_at'])) ?></p>

                <?php if ($hideUntilNextDay): ?>
                    <div class="alert alert-info" style="display:inline-block; margin-top:14px;">
                        ⏳ Results and the course leaderboard will be revealed tomorrow!
                    </div>
                <?php elseif ($existingSub['is_evaluated']): ?>
                    <div style="margin:20px 0; background:var(--surface-0); padding:20px; border-radius:14px; display:inline-block; max-width:600px; width:100%; text-align:left;">
                        <div style="text-align:center; margin-bottom:12px;">
                            <div style="font-size:12px; text-transform:uppercase; color:var(--il-muted); font-weight:700;">Final Score Awarded</div>
                            <div style="font-size:36px; font-weight:800; font-family:'JetBrains Mono', monospace; color:var(--il-primary);">
                                <?= (float)$existingSub['score_obtained'] ?> / <?= (float)$assessment['total_marks'] ?>
                            </div>
                        </div>
                        <?php if (!empty($existingSub['teacher_feedback'])): ?>
                            <div style="margin-top:14px; padding:12px 16px; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; font-size:13.5px; line-height:1.6; color:#1E293B;">
                                <strong style="color:#0F172A; display:block; margin-bottom:4px;">Evaluation &amp; Step Analysis:</strong>
                                <?= nl2br(Helper::e($existingSub['teacher_feedback'])) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="alert alert-info" style="display:inline-block; margin-top:14px;">
                        Your submission contains questions requiring teacher manual evaluation. Check back soon for your graded marks!
                    </div>
                <?php endif; ?>
                <br>
                <div style="display:inline-flex; gap:10px; flex-wrap:wrap; justify-content:center;" class="mt-3">
                    <?php if (!$hideUntilNextDay): ?>
                        <a href="/student/performance?assessment_id=<?= (int)$assessment['id'] ?>" class="btn btn-outline-primary">📊 View Answers &amp; Report</a>
                    <?php endif; ?>
                    <a href="/student/assessments" class="btn btn-primary">Back to Assessments</a>
                </div>
            </div>
            <script>try { localStorage.removeItem('exam_draft_<?= (int)$assessment['id'] ?>_<?= (int)$studentId ?>'); } catch (e) {}</script>
        <?php elseif ($showInstructions): ?>
            <?php
                $hasNegMarks = false;
                foreach ($questions as $qq) {
                    if (!empty($qq['negative_marks']) && (float)$qq['negative_marks'] > 0) {
                        $hasNegMarks = true;
                        break;
                    }
                }
            ?>
            <div class="card" style="padding:28px;">
                <div style="display:flex; align-items:center; gap:10px; margin-bottom:14px;">
                    <span style="font-size:28px;">📋</span>
                    <div>
                        <h2 style="margin:0; font-size:20px;">Test Instructions</h2>
                        <p class="muted" style="margin:2px 0 0; font-size:13px;">Please read all rules carefully before starting. Your timer begins when you click <strong>Start Test</strong>.</p>
                    </div>
                </div>

                <div class="grid grid-3" style="gap:10px; margin:16px 0;">
                    <div style="padding:12px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:10px;">
                        <div class="muted" style="font-size:11.5px; font-weight:700;">QUESTIONS</div>
                        <div style="font-size:18px; font-weight:800;"><?= count($questions) ?> Questions</div>
                    </div>
                    <div style="padding:12px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:10px;">
                        <div class="muted" style="font-size:11.5px; font-weight:700;">TOTAL MARKS</div>
                        <div style="font-size:18px; font-weight:800;"><?= (float)$assessment['total_marks'] ?> Points</div>
                    </div>
                    <div style="padding:12px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:10px;">
                        <div class="muted" style="font-size:11.5px; font-weight:700;">TIME LIMIT</div>
                        <div style="font-size:18px; font-weight:800;">
                            <?= !empty($assessment['duration_minutes']) ? ((int)$assessment['duration_minutes'] . ' Mins') : 'Untimed' ?>
                            <?= !empty($assessment['per_question_seconds']) ? (' · ' . (int)$assessment['per_question_seconds'] . 's/q') : '' ?>
                        </div>
                    </div>
                </div>

                <?php if (!empty($assessment['instructions'])): ?>
                    <div class="alert alert-info" style="margin:14px 0;">
                        <strong>Test Guidelines:</strong><br><?= nl2br(Helper::e($assessment['instructions'])) ?>
                    </div>
                <?php endif; ?>

                <div style="background:var(--surface-0); border:1px solid var(--il-border); border-radius:12px; padding:16px 18px; margin:16px 0;">
                    <h3 style="margin:0 0 10px; font-size:15px;">⚠️ Important Examination Rules</h3>
                    <ul style="margin:0; padding-left:20px; line-height:1.75; font-size:13.5px;">
                        <li><strong>Single Attempt:</strong> You can submit this test only once. Once submitted, answers cannot be edited.</li>
                        <?php if ($hasCountdown): ?>
                            <li><strong>Auto-Submit on Timeout:</strong> When the countdown timer (or your allotted time slot) ends, your test will be submitted automatically.</li>
                        <?php endif; ?>
                        <?php if (!empty($assessment['per_question_seconds'])): ?>
                            <li><strong>Per-Question Timer (<?= (int)$assessment['per_question_seconds'] ?>s):</strong> Each question has a fixed timer and automatically advances to the next question when time runs out, submitting after the last question.</li>
                        <?php endif; ?>
                        <li><strong>Proctored Window (No Tab Switching):</strong> Do <strong>not</strong> switch tabs, minimize the browser, or leave the test window — doing so will automatically submit and complete your test.</li>
                        <?php if ($hasNegMarks): ?>
                            <li><strong>Negative Marking:</strong> Incorrect answers carry negative marks as specified on each question. Unanswered questions carry 0 marks.</li>
                        <?php else: ?>
                            <li><strong>No Negative Marking:</strong> Unanswered and incorrect answers carry 0 deduction unless stated otherwise.</li>
                        <?php endif; ?>
                        <?php if (!empty($assessment['course_id'])): ?>
                            <li><strong>Results &amp; Leaderboard:</strong> Your answers are saved immediately upon submission; scores, answer keys, and the course leaderboard reveal tomorrow.</li>
                        <?php endif; ?>
                    </ul>
                </div>

                <label style="display:flex; align-items:center; gap:10px; margin:16px 0; cursor:pointer; font-size:14px; font-weight:600;">
                    <input type="checkbox" id="agreeInstructionsChk" style="width:18px; height:18px;">
                    <span>I have read and understood all the instructions and rules above.</span>
                </label>

                <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-top:16px;">
                    <a href="/student/assessments" class="btn btn-outline-secondary">← Back</a>
                    <a href="?id=<?= (int)$assessment['id'] ?>&amp;start=1" id="startTestBtn" class="btn btn-primary" style="opacity:0.55; pointer-events:none;">Start Test →</a>
                </div>
            </div>
            <script>
            (function() {
                const chk = document.getElementById('agreeInstructionsChk');
                const btn = document.getElementById('startTestBtn');
                if (!chk || !btn) return;
                chk.addEventListener('change', function() {
                    btn.style.opacity = chk.checked ? '1' : '0.55';
                    btn.style.pointerEvents = chk.checked ? 'auto' : 'none';
                });
            })();
            </script>
        <?php else: ?>
            <?php if (!empty($assessment['instructions'])): ?>
                <div class="alert alert-info" style="margin-bottom:20px;">
                    <strong>Instructions:</strong> <?= nl2br(Helper::e($assessment['instructions'])) ?>
                </div>
            <?php endif; ?>

            <form method="post" action="/student/assessment-submit-handler.php" id="assessmentForm" enctype="multipart/form-data">
                <input type="hidden" name="assessment_id" value="<?= (int)$assessment['id'] ?>">
                <input type="hidden" name="csrf" value="<?= Helper::e(\App\Session::csrfToken()) ?>">
                <input type="hidden" name="tab_switches" id="tabSwitchesInput" value="0">
                <div style="margin-bottom:12px; padding:10px 14px; background:#FFF7ED; border:1px solid #FED7AA; color:#9A3412; border-radius:10px; font-size:12.5px; font-weight:600;">
                    🔒 Proctored Exam: Do <strong>NOT</strong> switch tabs, minimize, or leave this window — doing so will automatically submit and complete your test.
                </div>
                <div id="tabWarningBanner" style="display:none; margin-bottom:12px; padding:10px 14px; background:#FEF2F2; border:1px solid #FECACA; color:#991B1B; border-radius:10px; font-size:13px; font-weight:600;"></div>

                <div style="display:flex; flex-direction:column; gap:18px;">
                    <?php foreach ($questions as $idx => $q): ?>
                        <?php
                            $qId = (string)($q['id'] ?? $idx);
                            $qType = $q['question_type'] ?? 'mcq';
                        ?>
                        <div class="card" style="padding:22px;">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:12px;">
                                <div style="display:flex; align-items:center; gap:8px;">
                                    <span class="badge" style="background:#1E293B; color:#fff; font-weight:700;">
                                        Q<?= $idx + 1 ?>
                                    </span>
                                    <span class="badge badge-<?= $q['difficulty'] === 'easy' ? 'success' : 'primary' ?>">
                                        <?= ucfirst(Helper::e($q['difficulty'] ?? 'medium')) ?>
                                    </span>
                                </div>
                                <span class="badge" style="background:#FEF3C7; color:#92400E; font-weight:700;">
                                    <?= (float)($q['marks'] ?? 1.0) ?> Mark<?= (float)($q['marks'] ?? 1.0) > 1 ? 's' : '' ?>
                                </span>
                            </div>

                            <div style="font-size:16px; font-weight:600; color:var(--il-text); margin-bottom:16px; line-height:1.5;">
                                <?= nl2br(Helper::e($q['question_text'])) ?>
                            </div>

                            <?php if ($qType === 'mcq' && !empty($q['options_json'])): ?>
                                <?php $opts = json_decode($q['options_json'], true) ?: []; ?>
                                <div style="display:grid; grid-template-columns:1fr; gap:8px;">
                                    <?php foreach ($opts as $oi => $opt): ?>
                                        <label style="display:flex; align-items:center; gap:12px; padding:10px 14px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:8px; cursor:pointer; font-size:14px;">
                                            <input type="radio" name="answers[<?= $qId ?>]" value="<?= Helper::e($opt) ?>" style="width:18px; height:18px;">
                                            <span><strong><?= chr(65 + $oi) ?>.</strong> <?= Helper::e($opt) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            <?php elseif ($qType === 'true_false'): ?>
                                <div style="display:flex; gap:14px;">
                                    <label style="flex:1; display:flex; align-items:center; gap:10px; padding:10px 16px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:8px; cursor:pointer;">
                                        <input type="radio" name="answers[<?= $qId ?>]" value="True" style="width:18px; height:18px;">
                                        <strong>True</strong>
                                    </label>
                                    <label style="flex:1; display:flex; align-items:center; gap:10px; padding:10px 16px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:8px; cursor:pointer;">
                                        <input type="radio" name="answers[<?= $qId ?>]" value="False" style="width:18px; height:18px;">
                                        <strong>False</strong>
                                    </label>
                                </div>
                            <?php else: ?>
                                <div>
                                    <!-- Math.AI Quick Formula Toolbar -->
                                    <div style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:8px; background:#F8FAFC; padding:6px 10px; border-radius:8px; border:1px solid #E2E8F0; align-items:center;">
                                        <span style="font-size:11px; font-weight:700; color:#64748B; margin-right:4px;">📐 Math.AI Toolbar:</span>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', '²')">x²</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', '³')">x³</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', '√(')">√</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', 'π')">π</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', ' ± ')">±</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', ' ÷ ')">÷</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', ' × ')">×</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', '°')">°</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', ' / ')">a/b</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" style="padding:2px 8px; font-size:12px;" onclick="insertMathSymbol('ans_<?= $qId ?>', 'Step: ')">+ Step</button>
                                    </div>
                                    <textarea id="ans_<?= $qId ?>" name="answers[<?= $qId ?>]" class="form-control ans-input" rows="4" placeholder="Type your step-by-step answer or calculation here..." oninput="updateKatexPreview('<?= $qId ?>')"></textarea>
                                    
                                    <!-- Live Math Preview Box -->
                                    <div id="preview_wrap_<?= $qId ?>" style="margin-top:8px; display:none; background:#F8FAFC; border:1px dashed #CBD5E1; border-radius:8px; padding:10px 14px;">
                                        <div style="font-size:11px; font-weight:700; color:#64748B; text-transform:uppercase; margin-bottom:4px;">📐 Live Rendered Math Preview:</div>
                                        <div id="preview_<?= $qId ?>" style="font-size:15px; color:#1E293B;"></div>
                                    </div>

                                    <!-- Optional Paper / Scratch Sheet Upload -->
                                    <div style="margin-top:10px; padding:10px 14px; background:#F0FDF4; border:1px solid #BBF7D0; border-radius:8px;">
                                        <label style="display:flex; align-items:center; justify-content:space-between; font-size:13px; font-weight:600; color:#166534; margin:0; cursor:pointer;">
                                            <span>📷 Upload Photo of Handwritten Working / Scratch Sheet (Optional)</span>
                                            <input type="file" name="working_photos[<?= $qId ?>]" accept="image/*,.pdf" style="font-size:12px; font-weight:normal;">
                                        </label>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div id="bottomActionBar" style="margin-top:24px; display:flex; justify-content:space-between; align-items:center; background:#fff; padding:18px 24px; border-radius:14px; border:1px solid var(--il-border);">
                    <div class="muted" style="font-size:13px;">
                        <span>🔒 Answers auto-saved locally in browser. Double-check before submitting.</span>
                    </div>
                    <div id="bottomActionSlot"></div>
                </div>
            </form>

            <script>
            // 1. Auto-save & LocalStorage Recovery
            const storageKey = 'exam_draft_<?= (int)$assessment['id'] ?>_<?= (int)$studentId ?>';
            const assessmentForm = document.getElementById('assessmentForm');
            const submitBtn = document.getElementById('submitBtn');

            function saveDraft() {
                const formData = new FormData(assessmentForm);
                const draft = {};
                for (let [k, v] of formData.entries()) {
                    if (k.startsWith('answers[')) {
                        draft[k] = v;
                    }
                }
                localStorage.setItem(storageKey, JSON.stringify(draft));
            }

            function loadDraft() {
                try {
                    const raw = localStorage.getItem(storageKey);
                    if (!raw) return;
                    const draft = JSON.parse(raw);
                    for (let [k, v] of Object.entries(draft)) {
                        const inputs = document.getElementsByName(k);
                        if (inputs.length) {
                            if (inputs[0].type === 'radio') {
                                for (let r of inputs) {
                                    if (r.value === v) r.checked = true;
                                }
                            } else {
                                inputs[0].value = v;
                                const match = k.match(/\[(.*?)\]/);
                                if (match && match[1]) {
                                    updateKatexPreview(match[1]);
                                }
                            }
                        }
                    }
                } catch(e) {}
            }

            // Restore draft on load
            loadDraft();

            // Auto-save on input changes
            assessmentForm.addEventListener('input', saveDraft);

            let isAutoSubmitting = false;
            let timerInterval = null;
            let qTimerInterval = null;

            function autoSubmitQuiz(bannerText, incrementTabSwitch = false) {
                if (isAutoSubmitting || !assessmentForm) return;
                isAutoSubmitting = true;
                if (timerInterval) clearInterval(timerInterval);
                if (qTimerInterval) clearInterval(qTimerInterval);
                if (incrementTabSwitch) {
                    const inp = document.getElementById('tabSwitchesInput');
                    if (inp) inp.value = String((parseInt(inp.value || '0', 10) || 0) + 1);
                }
                const banner = document.getElementById('tabWarningBanner');
                if (banner && bannerText) {
                    banner.style.display = 'block';
                    banner.textContent = bannerText;
                }
                try { localStorage.removeItem(storageKey); } catch (e) {}
                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.innerHTML = 'Auto-submitting... ⏳';
                }
                assessmentForm.submit();
            }

            // Double submission lock
            assessmentForm.addEventListener('submit', function(e) {
                if (isAutoSubmitting || submitBtn.disabled) {
                    e.preventDefault();
                    return false;
                }
                if (!confirm('Are you ready to submit your assessment? Once submitted, you cannot change your answers.')) {
                    e.preventDefault();
                    return false;
                }
                isAutoSubmitting = true;
                if (timerInterval) clearInterval(timerInterval);
                if (qTimerInterval) clearInterval(qTimerInterval);
                submitBtn.disabled = true;
                submitBtn.innerHTML = 'Submitting answers... ⏳';
                localStorage.removeItem(storageKey);
            });

            // 2. KaTeX Live Equation Preview
            function updateKatexPreview(qId) {
                const textarea = document.getElementById('ans_' + qId);
                const wrap = document.getElementById('preview_wrap_' + qId);
                const prev = document.getElementById('preview_' + qId);
                if (!textarea || !wrap || !prev) return;

                const val = textarea.value.trim();
                if (!val) {
                    wrap.style.display = 'none';
                    return;
                }

                wrap.style.display = 'block';
                if (window.renderMathInElement) {
                    prev.textContent = val;
                    renderMathInElement(prev, {
                        delimiters: [
                            {left: '$$', right: '$$', display: true},
                            {left: '$', right: '$', display: false},
                            {left: '\\(', right: '\\)', display: false},
                            {left: '\\[', right: '\\]', display: true}
                        ],
                        throwOnError: false
                    });
                } else {
                    prev.textContent = val;
                }
            }

            <?php if ($hasCountdown): ?>
                let timeLeft = <?= (int)$remainingSeconds ?>;
                const timerEl = document.getElementById('assessmentCountdown');

                function renderCountdown() {
                    if (!timerEl) return;
                    const s = Math.max(0, timeLeft);
                    const mins = Math.floor(s / 60);
                    const secs = s % 60;
                    timerEl.textContent = `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
                    if (s < 300) timerEl.style.color = '#EF4444';
                }

                renderCountdown();
                if (timeLeft <= 0) {
                    autoSubmitQuiz('⏱️ Time is up — submitting your quiz automatically...');
                } else {
                    timerInterval = setInterval(() => {
                        timeLeft--;
                        renderCountdown();
                        if (timeLeft <= 0) {
                            autoSubmitQuiz('⏱️ Time is up — submitting your quiz automatically...');
                        }
                    }, 1000);
                }
            <?php endif; ?>

            <?php $perQSec = (int)($assessment['per_question_seconds'] ?? 0); if ($perQSec > 0): ?>
                // Per-question timer mode (Classplus-style timed sprint)
                const qCards = Array.from(document.querySelectorAll('#assessmentForm .card'));
                if (qCards.length > 0) {
                    let qIdx = 0;
                    let qSec = <?= $perQSec ?>;
                    const qBar = document.createElement('div');
                    qBar.style.cssText = 'display:flex;justify-content:space-between;align-items:center;background:#FEF3C7;border:1px solid #F59E0B;padding:10px 16px;border-radius:10px;margin-bottom:14px;font-weight:700;color:#92400E;';
                    qBar.innerHTML = '<span id="qStepLabel">Question 1 of ' + qCards.length + '</span><span id="qSecLabel">⏱ ' + qSec + 's</span>';
                    const formEl = document.getElementById('assessmentForm');
                    formEl.insertBefore(qBar, formEl.firstChild);

                    const nextBtn = document.createElement('button');
                    nextBtn.type = 'button';
                    nextBtn.className = 'btn btn-outline-primary';
                    nextBtn.textContent = 'Next Question →';
                    nextBtn.onclick = () => advanceQuestion();
                    const bottomSlot = document.getElementById('bottomActionSlot');
                    if (bottomSlot) {
                        bottomSlot.appendChild(nextBtn);
                    }

                    function showQuestion(idx) {
                        qCards.forEach((c, i) => { c.style.display = (i === idx) ? 'block' : 'none'; });
                        document.getElementById('qStepLabel').textContent = 'Question ' + (idx + 1) + ' of ' + qCards.length;
                        qSec = <?= $perQSec ?>;
                        document.getElementById('qSecLabel').textContent = '⏱ ' + qSec + 's';
                        nextBtn.style.display = (idx < qCards.length - 1) ? 'inline-block' : 'none';
                    }

                    function advanceQuestion() {
                        if (qIdx < qCards.length - 1) {
                            qIdx++;
                            showQuestion(qIdx);
                        } else {
                            autoSubmitQuiz('⏱️ All questions completed — submitting your quiz automatically...');
                        }
                    }

                    showQuestion(0);
                    qTimerInterval = setInterval(() => {
                        qSec--;
                        const lbl = document.getElementById('qSecLabel');
                        if (lbl) lbl.textContent = '⏱ ' + Math.max(0, qSec) + 's';
                        if (qSec <= 0) advanceQuestion();
                    }, 1000);
                }
            <?php endif; ?>
            </script>
        <?php endif; ?>
    </div>
</section>

<script>
<?php if (!$isSubmitted && !$showInstructions): ?>
(function() {
    function autoCompleteOnLeave(reason) {
        if (typeof isAutoSubmitting !== 'undefined' && isAutoSubmitting) return;
        const active = document.activeElement;
        if (reason === 'blur' && active && active.tagName === 'INPUT' && active.type === 'file') return;
        if (typeof autoSubmitQuiz === 'function') {
            autoSubmitQuiz('⚠️ Tab switch / window minimize detected — submitting your test automatically...', true);
        }
    }

    document.addEventListener('visibilitychange', function() {
        if (document.hidden) autoCompleteOnLeave('visibility');
    });
    window.addEventListener('blur', function() {
        setTimeout(function() {
            if (!document.hasFocus()) autoCompleteOnLeave('blur');
        }, 150);
    });
})();
<?php endif; ?>
function insertMathSymbol(textareaId, symbol) {
    const el = document.getElementById(textareaId);
    if (!el) return;
    const start = el.selectionStart || 0;
    const end = el.selectionEnd || 0;
    const text = el.value;
    el.value = text.substring(0, start) + symbol + text.substring(end);
    el.focus();
    el.setSelectionRange(start + symbol.length, start + symbol.length);
}
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>
