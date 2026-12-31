<?php
use App\AiqcVerification;
use App\Auth;
use App\Database;
use App\Helper;
use App\School;
use App\Session;

Auth::requireLogin();
$user = Auth::user();
$userId = (int)$user['id'];
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : null;
if (!School::isQuizWiz($schoolId) && !Auth::isSuperAdmin()) {
    Session::flash('error', 'Daily Quiz is only available inside the QuizWiz portal.');
    Helper::redirect('/dashboard');
}

$db = Database::connect();
$quizMode = (($_GET['mode'] ?? $_POST['mode'] ?? 'daily') === 'weekly') ? 'weekly' : 'daily';
$periodKey = $quizMode === 'weekly' ? date('o-\WW') : date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'record_attempt') {
    header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $json = $raw ? json_decode($raw, true) : null;
    $csrf = $json['csrf'] ?? ($_POST['csrf'] ?? null);
    if (!Session::verifyCsrf($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
        exit;
    }
    $m = (($json['mode'] ?? 'daily') === 'weekly') ? 'weekly' : 'daily';
    $pk = $m === 'weekly' ? date('o-\WW') : date('Y-m-d');
    $res = AiqcVerification::recordChampionshipAttempt(
        $db,
        $userId,
        $m,
        $pk,
        max(0, (int)($json['correct'] ?? 0)),
        max(0, (int)($json['wrong'] ?? 0)),
        max(0, (int)($json['unanswered'] ?? 0))
    );
    echo json_encode(['success' => true] + $res);
    exit;
}

$aiqcSummary = AiqcVerification::getStudentChampionshipSummary($db, $userId);
$aiqcLeaderboard = AiqcVerification::getOfficialLeaderboard($db, 20);
$scoringCfg = AiqcVerification::getScoringConfig();

$questions = [];
try {
    $limit = $quizMode === 'weekly' ? 10 : 5;
    $st = $db->prepare("
        SELECT q.id, q.question_text, q.options_json, q.correct_answer, q.explanation
        FROM question_bank q
        LEFT JOIN schools s ON s.id = q.school_id
        WHERE q.question_type = 'mcq'
          AND (q.school_id IS NULL OR UPPER(s.name) LIKE '%QUIZWIZ%' OR UPPER(s.code) = 'QUIZWIZ')
        ORDER BY q.id DESC
        LIMIT ?
    ");
    $st->bindValue(1, $limit, PDO::PARAM_INT);
    $st->execute();
    foreach ($st->fetchAll() as $row) {
        $opts = json_decode((string)$row['options_json'], true) ?: [];
        if (count($opts) >= 2) {
            $questions[] = [
                'q' => $row['question_text'],
                'options' => $opts,
                'answer' => $row['correct_answer'],
                'explanation' => $row['explanation'] ?? ''
            ];
        }
    }
} catch (\Throwable $e) {}

if (empty($questions)) {
    $questions = [
        ['q' => 'Which gas do green plants absorb from the air during photosynthesis?', 'options' => ['Oxygen', 'Carbon Dioxide', 'Nitrogen', 'Hydrogen'], 'answer' => 'Carbon Dioxide', 'explanation' => 'Plants absorb CO2 through stomata to synthesize glucose.'],
        ['q' => 'Which is the nearest star to planet Earth?', 'options' => ['Proxima Centauri', 'The Sun', 'Alpha Centauri A', 'Sirius'], 'answer' => 'The Sun', 'explanation' => 'The Sun is our closest star at ~150 million km.'],
        ['q' => 'Which country has the only non-rectangular national flag?', 'options' => ['Nepal', 'Bhutan', 'India', 'Japan'], 'answer' => 'Nepal', 'explanation' => 'Nepal uses two stacked triangles.'],
    ];
}

$pageTitle = ($quizMode === 'weekly' ? "Weekly Championship Quiz" : "Today's Daily Quiz") . " — QuizWiz";
require \App\Helper::view('layouts/header.php');
?>
<section style="background:linear-gradient(135deg,#1E1B4B 0%,#312E81 100%); color:#fff; padding:40px 0; text-align:center;">
    <div class="container-narrow">
        <span class="badge" style="background:#FF7A18; color:#fff; font-weight:700; margin-bottom:10px;"><?= $quizMode === 'weekly' ? 'WEEKLY CHAMPIONSHIP CHALLENGE' : 'FRESH DAILY CHALLENGE ACTIVE' ?></span>
        <h1 style="margin:0; font-size:32px; color:#fff;"><?= $quizMode === 'weekly' ? 'Weekly QuizWiz Challenge' : "Today's Daily Quiz" ?></h1>
        <p style="margin:8px 0 0; color:#C7D2FE;">Scoring: +<?= (int)$scoringCfg['correct_points'] ?> correct, <?= (int)$scoringCfg['wrong_points'] ?> incorrect, 0 unanswered (min 0).
            <?= $aiqcSummary['eligible']
                ? '🏆 Official AIQC 2027 Eligibility Active!'
                : 'Free Practice Mode (<a href="/all-india-quiz-championship-2027/verify-purchase" style="color:#FDE68A; text-decoration:underline;">Verify AIQC 2027 purchase</a> for official points).' ?>
        </p>
        <div style="margin-top:12px; display:flex; gap:8px; justify-content:center;">
            <a href="/daily-quiz?mode=daily" class="btn btn-sm <?= $quizMode === 'daily' ? 'btn-primary' : 'btn-outline' ?>" style="<?= $quizMode !== 'daily' ? 'color:#fff;border-color:rgba(255,255,255,0.4);' : '' ?>">Daily Quiz</a>
            <a href="/daily-quiz?mode=weekly" class="btn btn-sm <?= $quizMode === 'weekly' ? 'btn-primary' : 'btn-outline' ?>" style="<?= $quizMode !== 'weekly' ? 'color:#fff;border-color:rgba(255,255,255,0.4);' : '' ?>">Weekly Quiz</a>
        </div>
    </div>
</section>

<section class="section-sm">
    <div class="container-narrow">
        <div id="quizBox" class="card" style="padding:26px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;">
                <span id="dqProgress" class="badge badge-primary">Question 1 of <?= count($questions) ?></span>
                <span id="dqTimer" class="badge" style="background:#FEF3C7; color:#92400E; font-weight:700;">⏱ 45s</span>
                <span id="dqScore" class="badge badge-success">Score: 0</span>
            </div>
            <h2 id="dqQuestion" style="margin:0 0 18px; font-size:20px;"></h2>
            <div id="dqOptions" style="display:grid; gap:10px;"></div>
            <div id="dqFeedback" style="margin-top:14px; display:none;"></div>
            <div style="margin-top:18px; text-align:right;">
                <button id="dqNextBtn" class="btn btn-primary" style="display:none;" onclick="nextDq()">Next Question →</button>
            </div>
        </div>

        <div id="dqResult" class="card" style="padding:36px; text-align:center; display:none;">
            <h2 style="margin:0 0 10px;">🎉 <?= $quizMode === 'weekly' ? 'Weekly' : 'Daily' ?> Sprint Complete!</h2>
            <p id="dqFinalText" style="font-size:18px; margin:0 0 10px;"></p>
            <p id="dqOfficialNote" style="font-size:14px; margin:0 0 20px; font-weight:600;"></p>
            <div style="display:flex; gap:12px; justify-content:center; flex-wrap:wrap;">
                <button class="btn btn-primary" onclick="location.reload()">Play Again (Practice)</button>
                <a href="/all-india-quiz-championship-2027/verify-purchase" class="btn btn-outline-primary">AIQC 2027 Status →</a>
            </div>
        </div>

        <!-- Official AIQC 2027 Championship Leaderboard (Approved Participants Only) -->
        <div class="card" style="padding:22px; margin-top:22px;">
            <h3 style="margin:0 0 6px; font-size:1.05rem;">🏆 Official AIQC 2027 Championship Leaderboard</h3>
            <p class="muted" style="margin:0 0 12px; font-size:13px;">Only manually approved AIQC 2027 participants earn official championship points and appear here. Ranked by total points, then overall accuracy.</p>
            <?php if (empty($aiqcLeaderboard)): ?>
                <p class="muted" style="font-size:13px;">No official championship scores recorded yet.</p>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse; font-size:13px;">
                        <thead><tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);"><th style="padding:6px;">Rank</th><th style="padding:6px;">Participant</th><th style="padding:6px;">School</th><th style="padding:6px;">Quizzes</th><th style="padding:6px;">Accuracy</th><th style="padding:6px;">Official Points</th></tr></thead>
                        <tbody>
                            <?php foreach ($aiqcLeaderboard as $idx => $lb): ?>
                                <tr style="border-bottom:1px solid var(--il-border,#E5E7EB);">
                                    <td style="padding:6px; font-weight:800;">#<?= $idx + 1 ?></td>
                                    <td style="padding:6px; font-weight:600;"><?= Helper::e((string)$lb['student_name']) ?></td>
                                    <td style="padding:6px;" class="muted"><?= Helper::e((string)$lb['school_name']) ?></td>
                                    <td style="padding:6px;"><?= (int)$lb['total_quizzes'] ?></td>
                                    <td style="padding:6px;"><?= Helper::e((string)$lb['overall_accuracy']) ?>%</td>
                                    <td style="padding:6px; font-weight:800; color:#059669;"><?= (int)$lb['total_points'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<script>
const dqData = <?= json_encode($questions) ?>;
const dqMode = <?= json_encode($quizMode) ?>;
const dqCsrf = <?= json_encode(Session::csrfToken()) ?>;
let dqIdx = 0, dqScore = 0, dqCorrect = 0, dqWrong = 0, dqUnans = 0, dqSec = 45, dqTimerId = null, dqAnswered = false;

function renderDq() {
    dqAnswered = false;
    dqSec = 45;
    const item = dqData[dqIdx];
    document.getElementById('dqProgress').textContent = `Question ${dqIdx + 1} of ${dqData.length}`;
    document.getElementById('dqTimer').textContent = `⏱ ${dqSec}s`;
    document.getElementById('dqQuestion').textContent = item.q;
    document.getElementById('dqFeedback').style.display = 'none';
    document.getElementById('dqNextBtn').style.display = 'none';

    const optsEl = document.getElementById('dqOptions');
    optsEl.innerHTML = '';
    item.options.forEach((opt, i) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.style.cssText = 'text-align:left; justify-content:flex-start; padding:12px 16px; border:1px solid var(--il-border); background:#fff; color:var(--il-text); border-radius:10px; cursor:pointer; font-size:15px; width:100%;';
        btn.textContent = String.fromCharCode(65 + i) + '. ' + opt;
        btn.onclick = () => pickDq(opt, btn);
        optsEl.appendChild(btn);
    });

    clearInterval(dqTimerId);
    dqTimerId = setInterval(() => {
        dqSec--;
        document.getElementById('dqTimer').textContent = `⏱ ${Math.max(0, dqSec)}s`;
        if (dqSec <= 0) {
            clearInterval(dqTimerId);
            if (!dqAnswered) {
                pickDq('', null);
                setTimeout(nextDq, 1200);
            }
        }
    }, 1000);
}

function pickDq(choice, btn) {
    if (dqAnswered) return;
    dqAnswered = true;
    clearInterval(dqTimerId);
    const item = dqData[dqIdx];
    const isUnans = !choice || String(choice).trim() === '';
    const ok = Boolean(!isUnans && String(choice).trim().toLowerCase() === String(item.answer || '').trim().toLowerCase());
    if (isUnans) { dqUnans++; }
    else if (ok) { dqCorrect++; dqScore += 4; }
    else { dqWrong++; dqScore = Math.max(0, dqScore - 1); }
    document.getElementById('dqScore').textContent = `Points: ${dqScore}`;

    // Highlight selected & correct option buttons directly
    const allBtns = Array.from(document.querySelectorAll('#dqOptions button'));
    allBtns.forEach(b => {
        b.disabled = true;
        const optText = b.textContent.replace(/^[A-Z]\.\s*/, '').trim().toLowerCase();
        if (optText === String(item.answer || '').trim().toLowerCase()) {
            b.style.background = '#DCFCE7';
            b.style.borderColor = '#16A34A';
            b.style.color = '#166534';
            b.style.fontWeight = '700';
        }
    });
    if (btn && !ok) {
        btn.style.background = '#FEE2E2';
        btn.style.borderColor = '#DC2626';
        btn.style.color = '#991B1B';
    }

    const fb = document.getElementById('dqFeedback');
    fb.style.cssText = ok
        ? 'margin-top:14px; padding:12px 16px; border-radius:10px; background:#DCFCE7; border:1px solid #86EFAC; color:#166534; display:block;'
        : 'margin-top:14px; padding:12px 16px; border-radius:10px; background:#FEE2E2; border:1px solid #FCA5A5; color:#991B1B; display:block;';
    fb.innerHTML = (ok ? '✅ Correct! ' : `❌ Correct answer: <strong>${item.answer}</strong>. `) + (item.explanation || '');

    const nextBtn = document.getElementById('dqNextBtn');
    nextBtn.style.display = 'inline-block';
    nextBtn.textContent = (dqIdx < dqData.length - 1) ? 'Next Question →' : 'See Result →';
}

function nextDq() {
    if (dqIdx < dqData.length - 1) {
        dqIdx++;
        renderDq();
    } else {
        document.getElementById('quizBox').style.display = 'none';
        document.getElementById('dqResult').style.display = 'block';
        document.getElementById('dqFinalText').textContent = `Points: ${dqScore} (${dqCorrect} correct, ${dqWrong} wrong, ${dqUnans} unanswered).`;
        fetch('/quizwiz/daily-quiz?action=record_attempt', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ csrf: dqCsrf, mode: dqMode, correct: dqCorrect, wrong: dqWrong, unanswered: dqUnans })
        })
        .then(r => r.json())
        .then(d => {
            const el = document.getElementById('dqOfficialNote');
            if (el && d && d.message) {
                el.textContent = d.message;
                el.style.color = d.official_recorded ? '#059669' : '#92400E';
            }
        })
        .catch(() => {});
    }
}

renderDq();
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>
