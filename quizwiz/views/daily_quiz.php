<?php
use App\AiqcVerification;
use App\Auth;
use App\Database;
use App\Helper;
use App\QuizRotation;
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
QuizRotation::ensureTables($db);
$quizMode = (($_GET['mode'] ?? $_POST['mode'] ?? 'daily') === 'weekly') ? 'weekly' : 'daily';
$periodKey = $quizMode === 'weekly' ? date('o-\WW') : date('Y-m-d');

// Server-side grading endpoint (never trusts client question IDs or correctness)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'submit_quiz') {
    header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $json = $raw ? json_decode($raw, true) : null;
    $csrf = $json['csrf'] ?? ($_POST['csrf'] ?? null);
    if (!Session::verifyCsrf($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);
        exit;
    }
    try {
        $m = (($json['mode'] ?? 'daily') === 'weekly') ? 'weekly' : 'daily';
        $pk = $m === 'weekly' ? date('o-\WW') : date('Y-m-d');
        $quizId = (int)($json['quiz_id'] ?? 0);
        $answers = is_array($json['answers'] ?? null) ? $json['answers'] : [];

        if ($m === 'weekly') {
            $res = QuizRotation::gradeWeeklyQuiz($db, $userId, $quizId, $pk, $answers);
        } else {
            $res = QuizRotation::gradeDailyQuiz($db, $userId, $quizId, $pk, $answers);
        }
        echo json_encode(['success' => true] + $res);
    } catch (\Throwable $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

$aiqcSummary = AiqcVerification::getStudentChampionshipSummary($db, $userId);
$aiqcLeaderboard = AiqcVerification::getOfficialLeaderboard($db, 20);
$scoringCfg = AiqcVerification::getScoringConfig();

$quizId = 0;
$quizTitle = $quizMode === 'weekly' ? 'Weekly Championship Quiz' : "Today's Daily Quiz (10 Questions)";
$quizSubtitle = '';
$clientQuestions = [];
$unavailableMsg = null;

if ($quizMode === 'weekly') {
    $wk = QuizRotation::getPublishedWeeklyQuiz($db, $periodKey);
    if (!$wk) {
        $unavailableMsg = "No official Weekly Quiz has been published for week {$periodKey} yet. Please check back later or play today's Daily Quiz.";
    } else {
        $quizId = (int)$wk['id'];
        $quizTitle = (string)$wk['title'];
        $quizSubtitle = (string)($wk['description'] ?: "Official Competition Week {$periodKey}");
        foreach ($wk['questions'] as $q) {
            $clientQuestions[] = [
                'id'         => (int)$q['id'],
                'q'          => (string)$q['question_text'],
                'options'    => $q['options'],
                'difficulty' => (string)$q['difficulty'],
            ];
        }
    }
} else {
    $draw = QuizRotation::drawDailyQuiz($db, $userId, $periodKey);
    if (empty($draw['sufficient'])) {
        $avail = (int)($draw['available_count'] ?? 0);
        $req   = (int)($draw['required_count'] ?? 10);
        $unavailableMsg = "Today's {$req}-question Daily Quiz is temporarily unavailable because only {$avail} eligible non-course questions are currently published. An administrator has been notified via system logs.";
    } else {
        $quizId = (int)$draw['daily_quiz_id'];
        $quizSubtitle = "Rotation Cycle #" . (int)$draw['cycle_number'] . " · 10 Unique Questions";
        foreach ($draw['questions'] as $q) {
            $clientQuestions[] = [
                'id'         => (int)$q['id'],
                'q'          => (string)$q['question_text'],
                'options'    => $q['options'],
                'difficulty' => (string)$q['difficulty'],
            ];
        }
    }
}

$pageTitle = ($quizMode === 'weekly' ? "Weekly Championship Quiz" : "Today's Daily Quiz") . " — QuizWiz";
require \App\Helper::view('layouts/header.php');
?>
<section style="background:linear-gradient(135deg,#1E1B4B 0%,#312E81 100%); color:#fff; padding:40px 0; text-align:center;">
    <div class="container-narrow">
        <span class="badge" style="background:#FF7A18; color:#fff; font-weight:700; margin-bottom:10px;"><?= $quizMode === 'weekly' ? 'WEEKLY CHAMPIONSHIP CHALLENGE' : 'FRESH DAILY CHALLENGE ACTIVE' ?></span>
        <h1 style="margin:0; font-size:30px; color:#fff;"><?= Helper::e($quizTitle) ?></h1>
        <?php if ($quizSubtitle !== ''): ?><p style="margin:6px 0 0; color:#E0E7FF; font-size:13px;"><?= Helper::e($quizSubtitle) ?></p><?php endif; ?>
        <p style="margin:8px 0 0; color:#C7D2FE;">Scoring: +<?= (int)$scoringCfg['correct_points'] ?> correct, <?= (int)$scoringCfg['wrong_points'] ?> incorrect, 0 unanswered (min 0).
            <?= $aiqcSummary['eligible']
                ? '🏆 Official AIQC 2027 Eligibility Active!'
                : 'Free Practice Mode (<a href="/all-india-quiz-championship-2027/verify-purchase" style="color:#FDE68A; text-decoration:underline;">Verify AIQC 2027 purchase</a> for official points).' ?>
        </p>
        <div style="margin-top:12px; display:flex; gap:8px; justify-content:center;">
            <a href="/daily-quiz?mode=daily" class="btn btn-sm <?= $quizMode === 'daily' ? 'btn-primary' : 'btn-outline' ?>" style="<?= $quizMode !== 'daily' ? 'color:#fff;border-color:rgba(255,255,255,0.4);' : '' ?>">Daily Quiz (10 Q)</a>
            <a href="/daily-quiz?mode=weekly" class="btn btn-sm <?= $quizMode === 'weekly' ? 'btn-primary' : 'btn-outline' ?>" style="<?= $quizMode !== 'weekly' ? 'color:#fff;border-color:rgba(255,255,255,0.4);' : '' ?>">Weekly Quiz</a>
        </div>
    </div>
</section>

<section class="section-sm">
    <div class="container-narrow">
        <?php if ($unavailableMsg !== null): ?>
            <div class="card" style="padding:28px; text-align:center; border-left:4px solid #F59E0B;">
                <h2 style="margin:0 0 8px; font-size:20px;">Quiz Currently Unavailable</h2>
                <p class="muted" style="margin:0 0 18px;"><?= Helper::e($unavailableMsg) ?></p>
                <a href="/dashboard" class="btn btn-primary btn-sm">← Back to Dashboard</a>
            </div>
        <?php else: ?>
            <div id="quizBox" class="card" style="padding:26px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; flex-wrap:wrap; gap:8px;">
                    <span id="dqProgress" class="badge badge-primary">Question 1 of <?= count($clientQuestions) ?></span>
                    <span id="dqTimer" class="badge" style="background:#FEF3C7; color:#92400E; font-weight:700;">⏱ 45s</span>
                </div>
                <h2 id="dqQuestion" style="margin:0 0 18px; font-size:20px;"></h2>
                <div id="dqOptions" style="display:grid; gap:10px;"></div>
                <div style="margin-top:18px; display:flex; justify-content:space-between; align-items:center;">
                    <button id="dqSkipBtn" type="button" class="btn btn-sm btn-ghost" onclick="skipDq()">Skip Question</button>
                    <button id="dqNextBtn" type="button" class="btn btn-primary" style="display:none;" onclick="nextDq()">Next Question →</button>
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
        <?php endif; ?>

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

<?php if ($unavailableMsg === null): ?>
<script>
const dqData = <?= json_encode($clientQuestions) ?>;
const dqMode = <?= json_encode($quizMode) ?>;
const dqQuizId = <?= (int)$quizId ?>;
const dqCsrf = <?= json_encode(Session::csrfToken()) ?>;
let dqIdx = 0, dqSec = 45, dqTimerId = null, dqLocked = false;
const dqAnswers = {};

function renderDq() {
    dqLocked = false;
    dqSec = 45;
    const item = dqData[dqIdx];
    document.getElementById('dqProgress').textContent = `Question ${dqIdx + 1} of ${dqData.length}`;
    document.getElementById('dqTimer').textContent = `⏱ ${dqSec}s`;
    document.getElementById('dqQuestion').textContent = item.q;
    document.getElementById('dqNextBtn').style.display = 'none';
    document.getElementById('dqSkipBtn').style.display = 'inline-block';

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
            skipDq();
        }
    }, 1000);
}

function pickDq(choice, btn) {
    if (dqLocked) return;
    dqLocked = true;
    clearInterval(dqTimerId);
    const item = dqData[dqIdx];
    dqAnswers[item.id] = choice;
    Array.from(document.querySelectorAll('#dqOptions button')).forEach(b => { b.disabled = true; });
    if (btn) {
        btn.style.background = '#EEF2FF';
        btn.style.borderColor = '#4F46E5';
        btn.style.fontWeight = '700';
    }
    document.getElementById('dqSkipBtn').style.display = 'none';
    const nextBtn = document.getElementById('dqNextBtn');
    nextBtn.style.display = 'inline-block';
    nextBtn.textContent = (dqIdx < dqData.length - 1) ? 'Next Question →' : 'Submit & Grade →';
}

function skipDq() {
    if (dqLocked) return;
    dqLocked = true;
    clearInterval(dqTimerId);
    const item = dqData[dqIdx];
    dqAnswers[item.id] = '';
    nextDq();
}

function nextDq() {
    if (dqIdx < dqData.length - 1) {
        dqIdx++;
        renderDq();
    } else {
        document.getElementById('quizBox').style.display = 'none';
        document.getElementById('dqResult').style.display = 'block';
        document.getElementById('dqFinalText').textContent = 'Grading on server...';
        fetch('/quizwiz/daily-quiz?action=submit_quiz', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ csrf: dqCsrf, mode: dqMode, quiz_id: dqQuizId, answers: dqAnswers })
        })
        .then(r => r.json())
        .then(d => {
            if (!d || !d.success) {
                document.getElementById('dqFinalText').textContent = (d && d.error) ? d.error : 'Unable to grade quiz.';
                return;
            }
            document.getElementById('dqFinalText').textContent = `Score: ${d.practice_points} pts (${d.correct} correct, ${d.wrong} wrong, ${d.unanswered} unanswered · ${d.accuracy_pct}% accuracy).`;
            const el = document.getElementById('dqOfficialNote');
            if (el && d.message) {
                el.textContent = d.message;
                el.style.color = d.official_recorded ? '#059669' : '#92400E';
            }
        })
        .catch(() => {
            document.getElementById('dqFinalText').textContent = 'Network error submitting quiz.';
        });
    }
}

renderDq();
</script>
<?php endif; ?>
<?php require \App\Helper::view('layouts/footer.php'); ?>
