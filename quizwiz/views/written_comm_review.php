<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\Helper;
use App\Session;
use App\WrittenCommunication;

Auth::requireRole('admin', 'school_admin', 'teacher');
$user     = Auth::user();
$schoolId = (int)($user['school_id'] ?? 0);
$isSuperAdmin = Auth::isSuperAdmin();
$restrictSchoolId = $isSuperAdmin ? null : ($schoolId > 0 ? $schoolId : -1);
$db       = Database::connect();
WrittenCommunication::ensureTables($db);

$flashOk  = null;
$flashErr = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'approve_wc') {
    if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        http_response_code(403);
        $flashErr = 'Invalid security token.';
    } else {
        try {
            $aid   = (int)($_POST['attempt_id'] ?? 0);
            $marks = is_array($_POST['final_marks'] ?? null) ? $_POST['final_marks'] : [];
            $notes = is_array($_POST['evaluator_notes'] ?? null) ? $_POST['evaluator_notes'] : [];
            $fb    = (string)($_POST['teacher_feedback'] ?? '');
            WrittenCommunication::approveReview($db, $aid, (int)$user['id'], $marks, $notes, $fb, $restrictSchoolId);
            $flashOk = "Attempt #{$aid} evaluated and published.";
        } catch (\Throwable $e) {
            if ($e->getMessage() === 'Attempt not found or access denied.') {
                http_response_code(403);
            }
            $flashErr = $e->getMessage();
        }
    }
}

$sql = "
    SELECT att.*, COALESCE(NULLIF(st.full_name, ''), u.email) AS student_name, u.email AS student_email
    FROM wc_attempts att
    JOIN users u ON u.id = att.student_user_id
    LEFT JOIN students st ON st.user_id = u.id
    WHERE att.status != 'in_progress'
";
$params = [];
if ($restrictSchoolId !== null) {
    $sql .= " AND att.school_id = ?";
    $params[] = $restrictSchoolId;
}
$sql .= " ORDER BY FIELD(att.status, 'pending_review', 'evaluated'), att.id DESC LIMIT 100";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$attempts = $stmt->fetchAll(PDO::FETCH_ASSOC);

$requestedId = isset($_GET['attempt_id']) ? (int)$_GET['attempt_id'] : 0;
$selectedId = $requestedId > 0 ? $requestedId : (int)($attempts[0]['id'] ?? 0);
$selectedReport = $selectedId > 0 ? WrittenCommunication::buildReport($db, $selectedId, null, $restrictSchoolId) : null;
if ($requestedId > 0 && $selectedReport === null) {
    http_response_code(403);
    $flashErr = $flashErr ?? 'Attempt not found or access denied.';
}

$pageTitle = 'Written Communication Review — QuizWiz';
require Helper::view('layouts/header.php');
?>
<div style="max-width:1120px; margin:0 auto; padding:24px 16px 48px;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
        <div>
            <h1 style="margin:0; font-size:1.5rem;">🧑‍🏫 Written Communication — Teacher Review &amp; Grading</h1>
            <p class="muted" style="margin:2px 0 0; font-size:0.9rem;">Review descriptive rubric suggestions, edit final marks, and identify Group C students needing support.</p>
        </div>
        <a href="/school" class="btn btn-sm btn-ghost">← Back to Panel</a>
    </div>

    <?php if ($flashOk): ?><div class="card" style="padding:12px; margin-bottom:14px; background:#ECFDF5; color:#065F46;"><?= Helper::e($flashOk) ?></div><?php endif; ?>
    <?php if ($flashErr): ?><div class="card" style="padding:12px; margin-bottom:14px; background:#FEF2F2; color:#991B1B;"><?= Helper::e($flashErr) ?></div><?php endif; ?>

    <div class="card" style="padding:16px; margin-bottom:18px;">
        <h2 style="margin:0 0 10px; font-size:1.05rem;">Student Submissions</h2>
        <?php if (empty($attempts)): ?>
            <p class="muted">No Written Communication submissions yet.</p>
        <?php else: ?>
            <table style="width:100%; border-collapse:collapse; font-size:13px;">
                <thead><tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);"><th style="padding:6px;">Student</th><th style="padding:6px;">Status</th><th style="padding:6px;">Objective</th><th style="padding:6px;">Final Total</th><th style="padding:6px;">Action</th></tr></thead>
                <tbody>
                    <?php foreach ($attempts as $a): ?>
                        <tr style="border-bottom:1px solid var(--il-border,#E5E7EB);">
                            <td style="padding:6px;"><strong><?= Helper::e($a['student_name']) ?></strong><br><span class="muted" style="font-size:11px;"><?= Helper::e($a['student_email']) ?></span></td>
                            <td style="padding:6px;"><?= Helper::e(ucwords(str_replace('_', ' ', $a['status']))) ?></td>
                            <td style="padding:6px;"><?= Helper::e((string)$a['objective_score']) ?> / 50</td>
                            <td style="padding:6px;"><?= $a['total_score'] !== null ? Helper::e((string)$a['total_score']) . ' / 100 (' . Helper::e((string)$a['performance_band']) . ')' : 'Pending Review' ?></td>
                            <td style="padding:6px;"><a href="/written-communication/review?attempt_id=<?= (int)$a['id'] ?>" class="btn btn-sm btn-ghost">Review →</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <?php if ($selectedReport): $sAtt = $selectedReport['attempt']; ?>
        <form method="post" action="/written-communication/review?attempt_id=<?= (int)$sAtt['id'] ?>" class="card" style="padding:20px;">
            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
            <input type="hidden" name="action" value="approve_wc">
            <input type="hidden" name="attempt_id" value="<?= (int)$sAtt['id'] ?>">
            <h2 style="margin:0 0 12px; font-size:1.1rem;">Evaluate Descriptive Answers — <?= Helper::e($sAtt['student_name']) ?></h2>

            <?php foreach ($selectedReport['descriptive_details'] as $dd): $qid = (int)$dd['question_id']; ?>
                <div style="padding:14px; border-radius:12px; border:1px solid var(--il-border,#E5E7EB); margin-bottom:12px;">
                    <strong><?= Helper::e($dd['section_label']) ?> (Max <?= Helper::e((string)$dd['max_marks']) ?>)</strong>
                    <p class="muted" style="font-size:12.5px; margin:4px 0 8px;"><?= Helper::e($dd['prompt']) ?></p>
                    <div style="padding:10px; border-radius:8px; background:var(--surface-2,#F9FAFB); font-size:13px; margin-bottom:10px; white-space:pre-wrap;"><?= Helper::e($dd['student_answer'] ?: '(Empty)') ?></div>
                    <div style="display:grid; grid-template-columns: 180px 1fr; gap:10px;">
                        <div>
                            <label style="font-size:12px; font-weight:700;">Final Marks (Sug: <?= Helper::e((string)($dd['suggested_marks'] ?? 0)) ?>)</label>
                            <input type="number" step="0.5" min="0" max="<?= Helper::e((string)$dd['max_marks']) ?>" name="final_marks[<?= $qid ?>]" value="<?= Helper::e((string)($dd['final_marks'] ?? $dd['suggested_marks'] ?? 0)) ?>" class="form-control" required>
                        </div>
                        <div>
                            <label style="font-size:12px; font-weight:700;">Question Evaluator Note</label>
                            <input type="text" name="evaluator_notes[<?= $qid ?>]" value="<?= Helper::e($dd['evaluator_notes']) ?>" class="form-control" placeholder="Strengths & specific grammar/structure advice">
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

            <div style="margin-bottom:12px;">
                <label style="font-size:12px; font-weight:700;">Overall Teacher Feedback</label>
                <textarea name="teacher_feedback" rows="3" class="form-control"><?= Helper::e((string)($sAtt['teacher_feedback'] ?? '')) ?></textarea>
            </div>
            <button type="submit" class="btn btn-primary">✅ Approve &amp; Publish Final Score</button>
        </form>
    <?php endif; ?>
</div>
<?php require Helper::view('layouts/footer.php'); ?>
