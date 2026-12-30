<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\Helper;
use App\Session;
use App\WrittenCommunication;

Auth::requireRole('student');
$user      = Auth::user();
$studentId = (int)$user['id'];
$schoolId  = !empty($user['school_id']) ? (int)$user['school_id'] : null;
$db        = Database::connect();

$assessId  = WrittenCommunication::ensureDefaultAssessment($db, $schoolId, $studentId);
$attempt   = WrittenCommunication::startOrResumeAttempt($db, $assessId, $studentId, $schoolId);
$attemptId = (int)$attempt['id'];

// AJAX Autosave endpoint
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_GET['action'] ?? $_POST['action'] ?? '') === 'autosave')) {
    header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $json = $raw ? json_decode($raw, true) : null;
    $csrf = $json['csrf'] ?? ($_POST['csrf'] ?? null);
    if (!Session::verifyCsrf($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
        exit;
    }
    $qid     = (int)($json['question_id'] ?? $_POST['question_id'] ?? 0);
    $secKey  = trim((string)($json['section_key'] ?? $_POST['section_key'] ?? ''));
    $ans     = (string)($json['answer'] ?? $_POST['answer'] ?? '');
    $flagged = !empty($json['flagged'] ?? $_POST['flagged'] ?? false);
    if ($qid > 0 && $secKey !== '') {
        WrittenCommunication::autosaveAnswer($db, $attemptId, $qid, $secKey, $ans, $flagged);
        echo json_encode(['success' => true, 'saved_at' => date('H:i:s')]);
        exit;
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid question payload']);
    exit;
}

// Final Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_wc') {
    if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        Session::flash('error', 'Invalid security token.');
        Helper::redirect('/written-communication');
    }
    $answers = is_array($_POST['answers'] ?? null) ? $_POST['answers'] : [];
    $flagged = array_map('intval', is_array($_POST['flagged'] ?? null) ? $_POST['flagged'] : []);
    WrittenCommunication::submitAttempt($db, $attemptId, $studentId, $answers, $flagged);
    Helper::redirect('/written-communication/report?attempt_id=' . $attemptId);
}

$cfg = WrittenCommunication::getDefaultConfig();
$qStmt = $db->prepare("SELECT * FROM wc_questions WHERE assessment_id = ? ORDER BY sort_order ASC, id ASC");
$qStmt->execute([$assessId]);
$questions = $qStmt->fetchAll(PDO::FETCH_ASSOC);

$savedMap = [];
$aStmt = $db->prepare("SELECT question_id, student_answer, is_flagged FROM wc_answers WHERE attempt_id = ?");
$aStmt->execute([$attemptId]);
foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $sa) {
    $savedMap[(int)$sa['question_id']] = $sa;
}

$elapsedSec   = max(0, time() - strtotime((string)$attempt['started_at']));
$remainingSec = max(0, ($cfg['duration_minutes'] * 60) - $elapsedSec);

$pageTitle = 'Written Communication Assessment — QuizWiz';
require Helper::view('layouts/header.php');
?>
<style>
.wc-exam-wrap { max-width: 1120px; margin: 0 auto; padding: 20px 16px 48px; }
.wc-topbar { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; padding:14px 18px; border-radius:14px; border:1px solid var(--il-border,#E5E7EB); background:var(--surface-1,#fff); margin-bottom:16px; position:sticky; top:68px; z-index:20; }
.wc-sec-tabs { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:16px; }
.wc-sec-tab { padding:8px 12px; border-radius:10px; border:1px solid var(--il-border,#E5E7EB); background:var(--surface-1,#fff); cursor:pointer; font-size:12.5px; font-weight:700; }
.wc-sec-tab.active { background:#2563EB; color:#fff; border-color:#2563EB; }
.wc-layout { display:grid; grid-template-columns: 1fr 270px; gap:16px; align-items:start; }
.wc-qcard { padding:18px; border-radius:14px; border:1px solid var(--il-border,#E5E7EB); background:var(--surface-1,#fff); margin-bottom:14px; }
.wc-palette { padding:16px; border-radius:14px; border:1px solid var(--il-border,#E5E7EB); background:var(--surface-1,#fff); position:sticky; top:146px; }
.wc-pgrid { display:grid; grid-template-columns:repeat(5, 1fr); gap:6px; margin:10px 0; }
.wc-pbtn { padding:7px 0; border-radius:8px; border:1px solid var(--il-border,#D1D5DB); background:var(--surface-2,#F9FAFB); font-weight:700; font-size:12px; cursor:pointer; }
.wc-pbtn.answered { background:#DCFCE7; border-color:#16A34A; color:#166534; }
.wc-pbtn.flagged { background:#FEF9C3; border-color:#EAB308; color:#854D0E; }
.wc-passage { padding:12px 14px; border-radius:10px; background:var(--surface-2,#F3F4F6); border-left:3px solid #2563EB; margin-bottom:10px; font-size:13.5px; line-height:1.55; }
@media (max-width: 900px) { .wc-layout { grid-template-columns: 1fr; } .wc-palette { position:static; } }
</style>

<div class="wc-exam-wrap">
    <div class="wc-topbar">
        <div>
            <div style="font-size:11px; font-weight:800; color:#2563EB; text-transform:uppercase;">✍️ Group C · 100 Marks · 90 Minutes</div>
            <h1 style="margin:2px 0 0; font-size:1.25rem;"><?= Helper::e($cfg['title']) ?></h1>
        </div>
        <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
            <span id="wcAutosaveBadge" class="muted" style="font-size:12px;">Draft synced</span>
            <span id="wcTimer" style="font-family:monospace; font-weight:800; font-size:1.1rem; padding:6px 12px; border-radius:10px; background:#EFF6FF; color:#1E40AF;">90:00</span>
            <button type="button" class="btn btn-primary btn-sm" onclick="confirmWcSubmit()">Submit Assessment</button>
        </div>
    </div>

    <div class="wc-sec-tabs" role="tablist">
        <?php $firstSec = true; foreach ($cfg['sections'] as $sk => $sm): ?>
            <button type="button" class="wc-sec-tab <?= $firstSec ? 'active' : '' ?>" data-sec="<?= Helper::e($sk) ?>" onclick="switchWcSection('<?= Helper::e($sk) ?>')">
                <?= Helper::e($sm['label']) ?> (<?= (int)$sm['max_marks'] ?>m · <?= (int)$sm['minutes'] ?>m)
            </button>
        <?php $firstSec = false; endforeach; ?>
    </div>

    <form id="wcExamForm" method="post" action="/written-communication">
        <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
        <input type="hidden" name="action" value="submit_wc">

        <div class="wc-layout">
            <div>
                <?php foreach ($questions as $idx => $q):
                    $qid     = (int)$q['id'];
                    $sk      = (string)$q['section_key'];
                    $saved   = $savedMap[$qid] ?? null;
                    $val     = (string)($saved['student_answer'] ?? '');
                    $flagged = !empty($saved['is_flagged']);
                    $opts    = !empty($q['options_json']) ? (json_decode((string)$q['options_json'], true) ?: []) : [];
                ?>
                    <div class="wc-qcard wc-sec-panel" id="qcard-<?= $qid ?>" data-sec="<?= Helper::e($sk) ?>" style="<?= $sk === 'vocabulary' ? '' : 'display:none;' ?>">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:8px;">
                            <span style="font-size:12px; font-weight:800; color:var(--il-primary);">Q<?= $idx + 1 ?> · <?= Helper::e($cfg['sections'][$sk]['label'] ?? $sk) ?> (<?= Helper::e((string)$q['max_marks']) ?> marks)</span>
                            <label style="font-size:12px; cursor:pointer; display:inline-flex; align-items:center; gap:4px;">
                                <input type="checkbox" name="flagged[]" value="<?= $qid ?>" <?= $flagged ? 'checked' : '' ?> onchange="wcMarkFlag(<?= $qid ?>, '<?= Helper::e($sk) ?>', this.checked)">
                                Mark for Review
                            </label>
                        </div>

                        <?php if (!empty($q['passage_text'])): ?>
                            <div class="wc-passage"><strong>Passage:</strong> <?= Helper::e($q['passage_text']) ?></div>
                        <?php endif; ?>

                        <p style="font-weight:600; margin:0 0 12px; line-height:1.5;"><?= Helper::e($q['prompt_text']) ?></p>

                        <?php if ($q['question_type'] === 'mcq'): ?>
                            <div style="display:flex; flex-direction:column; gap:8px;">
                                <?php foreach ($opts as $optKey => $optText): ?>
                                    <label style="display:flex; align-items:flex-start; gap:8px; padding:8px 10px; border-radius:8px; border:1px solid var(--il-border,#E5E7EB); cursor:pointer;">
                                        <input type="radio" name="answers[<?= $qid ?>]" value="<?= Helper::e((string)$optKey) ?>" <?= $val === (string)$optKey ? 'checked' : '' ?> onchange="wcSaveAnswer(<?= $qid ?>, '<?= Helper::e($sk) ?>', this.value)">
                                        <span><strong><?= Helper::e((string)$optKey) ?>.</strong> <?= Helper::e((string)$optText) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <textarea name="answers[<?= $qid ?>]" id="ta-<?= $qid ?>" rows="7" class="form-control" placeholder="Write your response here..." oninput="wcUpdateWords(<?= $qid ?>); wcDebounceSave(<?= $qid ?>, '<?= Helper::e($sk) ?>', this.value);" style="width:100%; resize:vertical;"><?= Helper::e($val) ?></textarea>
                            <div style="display:flex; justify-content:space-between; font-size:12px; margin-top:6px;" class="muted">
                                <span>Word Count: <strong id="wc-words-<?= $qid ?>">0</strong></span>
                                <?php if (!empty($q['word_limit_min']) || !empty($q['word_limit_max'])): ?>
                                    <span>Recommended: <?= (int)($q['word_limit_min'] ?? 0) ?>–<?= (int)($q['word_limit_max'] ?? 300) ?> words</span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <aside class="wc-palette">
                <strong style="font-size:13px;">Question Navigator</strong>
                <div class="wc-pgrid">
                    <?php foreach ($questions as $idx => $q):
                        $qid = (int)$q['id'];
                        $sk  = (string)$q['section_key'];
                        $saved = $savedMap[$qid] ?? null;
                        $cls = !empty($saved['is_flagged']) ? 'flagged' : (trim((string)($saved['student_answer'] ?? '')) !== '' ? 'answered' : '');
                    ?>
                        <button type="button" id="pbtn-<?= $qid ?>" class="wc-pbtn <?= $cls ?>" onclick="jumpToWcQuestion(<?= $qid ?>, '<?= Helper::e($sk) ?>')"><?= $idx + 1 ?></button>
                    <?php endforeach; ?>
                </div>
                <div style="font-size:11.5px;" class="muted">
                    Green = Answered · Yellow = Marked · Grey = Unanswered
                </div>
                <button type="button" class="btn btn-primary btn-sm" style="width:100%; margin-top:12px;" onclick="confirmWcSubmit()">Finish &amp; Submit</button>
            </aside>
        </div>
    </form>
</div>

<script>
const WC_CSRF = <?= json_encode(Session::csrfToken()) ?>;
let wcSeconds = <?= (int)$remainingSec ?>;
const wcTimers = {};

function switchWcSection(secKey) {
    document.querySelectorAll('.wc-sec-tab').forEach(b => b.classList.toggle('active', b.dataset.sec === secKey));
    document.querySelectorAll('.wc-sec-panel').forEach(c => { c.style.display = c.dataset.sec === secKey ? 'block' : 'none'; });
}

function jumpToWcQuestion(qid, secKey) {
    switchWcSection(secKey);
    const el = document.getElementById('qcard-' + qid);
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function wcCountWords(text) {
    const t = text.trim();
    return t ? t.split(/\s+/).length : 0;
}

function wcUpdateWords(qid) {
    const ta = document.getElementById('ta-' + qid);
    const out = document.getElementById('wc-words-' + qid);
    if (ta && out) out.textContent = String(wcCountWords(ta.value));
}

document.querySelectorAll('textarea[id^="ta-"]').forEach(ta => wcUpdateWords(ta.id.replace('ta-', '')));

function wcSaveAnswer(qid, secKey, answer) {
    const pbtn = document.getElementById('pbtn-' + qid);
    if (pbtn && !pbtn.classList.contains('flagged')) {
        pbtn.classList.toggle('answered', answer.trim() !== '');
    }
    const badge = document.getElementById('wcAutosaveBadge');
    if (badge) badge.textContent = 'Saving...';
    fetch('/written-communication?action=autosave', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ csrf: WC_CSRF, question_id: qid, section_key: secKey, answer: answer })
    }).then(r => r.json()).then(d => {
        if (badge && d.success) badge.textContent = 'Saved at ' + d.saved_at;
    }).catch(() => { if (badge) badge.textContent = 'Save retry pending'; });
}

function wcDebounceSave(qid, secKey, val) {
    clearTimeout(wcTimers[qid]);
    wcTimers[qid] = setTimeout(() => wcSaveAnswer(qid, secKey, val), 600);
}

function wcMarkFlag(qid, secKey, isFlagged) {
    const pbtn = document.getElementById('pbtn-' + qid);
    if (pbtn) pbtn.classList.toggle('flagged', isFlagged);
    const ta = document.getElementById('ta-' + qid);
    const checked = document.querySelector('input[name="answers[' + qid + ']"]:checked');
    const ans = ta ? ta.value : (checked ? checked.value : '');
    fetch('/written-communication?action=autosave', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ csrf: WC_CSRF, question_id: qid, section_key: secKey, answer: ans, flagged: isFlagged })
    });
}

function confirmWcSubmit() {
    if (confirm('Submit your Written Communication Assessment now? You will not be able to edit answers after submission.')) {
        document.getElementById('wcExamForm').submit();
    }
}

setInterval(() => {
    if (wcSeconds <= 0) {
        document.getElementById('wcExamForm').submit();
        return;
    }
    wcSeconds--;
    const m = Math.floor(wcSeconds / 60);
    const s = wcSeconds % 60;
    const el = document.getElementById('wcTimer');
    if (el) el.textContent = String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
}, 1000);
</script>
<?php require Helper::view('layouts/footer.php'); ?>
