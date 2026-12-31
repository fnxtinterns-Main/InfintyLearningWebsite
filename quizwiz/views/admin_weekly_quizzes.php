<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\Helper;
use App\QuizRotation;
use App\Session;

Auth::requireRole('admin');
$user    = Auth::user();
$adminId = (int)$user['id'];
$db      = Database::connect();
QuizRotation::ensureTables($db);

$flashOk  = Session::flash('success');
$flashErr = Session::flash('error');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        http_response_code(403);
        $flashErr = 'Invalid security token.';
    } else {
        $op = trim((string)($_POST['action'] ?? ''));
        try {
            if ($op === 'save_draft') {
                $qids = is_array($_POST['question_ids'] ?? null) ? $_POST['question_ids'] : [];
                $saved = QuizRotation::saveWeeklyDraft($db, $adminId, $_POST, $qids);
                Session::flash('success', "Weekly quiz '{$saved['title']}' ({$saved['week_key']}) saved with " . count($saved['questions']) . " questions.");
                Helper::redirect('/admin/weekly-quizzes?edit=' . (int)$saved['id']);
            } elseif ($op === 'publish_weekly') {
                $wid = (int)($_POST['weekly_quiz_id'] ?? 0);
                $pub = QuizRotation::publishWeeklyQuiz($db, $wid, $adminId);
                Session::flash('success', "Weekly quiz '{$pub['title']}' ({$pub['week_key']}) is now PUBLISHED.");
                Helper::redirect('/admin/weekly-quizzes?edit=' . $wid);
            } elseif ($op === 'unpublish_weekly') {
                $wid = (int)($_POST['weekly_quiz_id'] ?? 0);
                QuizRotation::unpublishWeeklyQuiz($db, $wid, $adminId);
                Session::flash('success', "Weekly quiz #{$wid} moved back to draft.");
                Helper::redirect('/admin/weekly-quizzes?edit=' . $wid);
            } elseif ($op === 'correct_weekly') {
                $wid = (int)($_POST['weekly_quiz_id'] ?? 0);
                $qids = is_array($_POST['question_ids'] ?? null) ? $_POST['question_ids'] : [];
                $reason = (string)($_POST['correction_reason'] ?? '');
                QuizRotation::correctPublishedWeeklyQuiz($db, $wid, $adminId, $qids, $reason);
                Session::flash('success', "Published weekly quiz #{$wid} updated via audited correction.");
                Helper::redirect('/admin/weekly-quizzes?edit=' . $wid);
            }
        } catch (\Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
}

$diag          = QuizRotation::getPoolDiagnostics($db);
$weeklyQuizzes = QuizRotation::listWeeklyQuizzes($db);
$editId        = (int)($_GET['edit'] ?? 0);
$editing       = $editId > 0 ? QuizRotation::getWeeklyQuizById($db, $editId) : null;
$selectedIds   = $editing ? array_map(fn($q) => (int)$q['id'], $editing['questions']) : [];
$previewId     = (int)($_GET['preview'] ?? 0);
$previewQuiz   = $previewId > 0 ? QuizRotation::getWeeklyQuizById($db, $previewId) : null;

$pageTitle = 'Admin Weekly Quizzes & Question Pool — QuizWiz';
require Helper::view('layouts/header.php');
?>
<div style="max-width:1200px; margin:0 auto; padding:24px 16px 48px;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px;">
        <div>
            <div style="font-size:11px; font-weight:800; color:#4F46E5; text-transform:uppercase;">📋 QuizWiz Competition &amp; Pool Manager</div>
            <h1 style="margin:4px 0 0; font-size:1.5rem;">Weekly Quizzes &amp; Daily Rotation Pool</h1>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="/admin" class="btn btn-sm btn-ghost">← Admin Dashboard</a>
            <a href="/admin/aiqc-verification" class="btn btn-sm btn-outline">🛡️ AIQC Verification</a>
        </div>
    </div>

    <?php if ($flashOk): ?><div class="card" style="padding:12px 16px; margin-bottom:14px; background:#ECFDF5; color:#065F46;"><?= Helper::e($flashOk) ?></div><?php endif; ?>
    <?php if ($flashErr): ?><div class="card" style="padding:12px 16px; margin-bottom:14px; background:#FEF2F2; color:#991B1B;"><?= Helper::e($flashErr) ?></div><?php endif; ?>

    <!-- Pool Diagnostics -->
    <?php if (!$diag['sufficient_for_daily']): ?>
        <div class="card" style="padding:14px 18px; margin-bottom:16px; background:#FEF3C7; color:#92400E; border-left:4px solid #F59E0B;">
            <strong>⚠️ Insufficient Daily Question Pool:</strong> Only <?= (int)$diag['total_eligible_daily'] ?> eligible non-course questions are available (10 required for a Daily Quiz).
        </div>
    <?php endif; ?>

    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(190px,1fr)); gap:12px; margin-bottom:20px;">
        <div class="card" style="padding:14px;"><div class="muted" style="font-size:12px;">Published Questions</div><div style="font-size:22px; font-weight:800;"><?= (int)$diag['total_published'] ?></div></div>
        <div class="card" style="padding:14px;"><div class="muted" style="font-size:12px;">Eligible Daily Pool</div><div style="font-size:22px; font-weight:800; color:<?= $diag['sufficient_for_daily'] ? '#059669' : '#DC2626' ?>;"><?= (int)$diag['total_eligible_daily'] ?></div></div>
        <div class="card" style="padding:14px;"><div class="muted" style="font-size:12px;">Excluded (Active Courses)</div><div style="font-size:22px; font-weight:800; color:#EA580C;"><?= (int)$diag['excluded_by_active_courses'] ?></div></div>
        <div class="card" style="padding:14px;"><div class="muted" style="font-size:12px;">Expired-Course Now Eligible</div><div style="font-size:22px; font-weight:800; color:#4F46E5;"><?= (int)$diag['expired_course_now_eligible'] ?></div></div>
    </div>

    <?php if ($previewQuiz): ?>
        <div class="card" style="padding:20px; margin-bottom:20px; border-left:4px solid #4F46E5;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <h2 style="margin:0; font-size:1.1rem; min-width:0; flex:1 1 200px;">Preview: <?= Helper::e((string)$previewQuiz['title']) ?> (<?= Helper::e((string)$previewQuiz['week_key']) ?>)</h2>
                <a href="/admin/weekly-quizzes?edit=<?= (int)$previewQuiz['id'] ?>" class="btn btn-sm btn-ghost" style="white-space:nowrap; flex-shrink:0;">Close Preview</a>
            </div>
            <p class="muted" style="font-size:13px;"><?= count($previewQuiz['questions']) ?> / <?= (int)$previewQuiz['required_question_count'] ?> questions · Status: <?= Helper::e(strtoupper((string)$previewQuiz['status'])) ?></p>
            <ol style="font-size:13px; padding-left:20px;">
                <?php foreach ($previewQuiz['questions'] as $pq): ?>
                    <li style="margin-bottom:8px;"><strong><?= Helper::e((string)$pq['question_text']) ?></strong> <span class="muted">(Ans: <?= Helper::e((string)$pq['correct_answer']) ?>)</span></li>
                <?php endforeach; ?>
            </ol>
        </div>
    <?php endif; ?>

    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,340px),1fr)); gap:18px; align-items:start;">
        <!-- Weekly Quiz Schedule List -->
        <div class="card" style="padding:16px; overflow-x:auto; min-width:0;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <h2 style="margin:0; font-size:1.05rem;">Weekly Quizzes</h2>
                <a href="/admin/weekly-quizzes" class="btn btn-sm btn-outline">+ New Weekly Quiz</a>
            </div>
            <?php if (empty($weeklyQuizzes)): ?>
                <p class="muted" style="font-size:13px;">No weekly quizzes created yet.</p>
            <?php else: ?>
                <table style="width:100%; border-collapse:collapse; font-size:13px;">
                    <thead><tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);"><th style="padding:6px;">Week</th><th style="padding:6px;">Title</th><th style="padding:6px;">Qs</th><th style="padding:6px;">Status</th><th style="padding:6px;">Actions</th></tr></thead>
                    <tbody>
                        <?php foreach ($weeklyQuizzes as $w): ?>
                            <tr style="border-bottom:1px solid var(--il-border,#E5E7EB);">
                                <td style="padding:6px;"><code><?= Helper::e((string)$w['week_key']) ?></code></td>
                                <td style="padding:6px;"><strong><?= Helper::e((string)$w['title']) ?></strong></td>
                                <td style="padding:6px;"><?= (int)$w['selected_count'] ?>/<?= (int)$w['required_question_count'] ?></td>
                                <td style="padding:6px;"><?= Helper::e(strtoupper((string)$w['status'])) ?></td>
                                <td style="padding:6px; display:flex; gap:6px; flex-wrap:wrap;">
                                    <a href="/admin/weekly-quizzes?edit=<?= (int)$w['id'] ?>" class="btn btn-sm btn-ghost">Edit</a>
                                    <a href="/admin/weekly-quizzes?preview=<?= (int)$w['id'] ?>" class="btn btn-sm btn-ghost">Preview</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Create / Edit Weekly Quiz Form -->
        <div class="card" style="padding:18px; min-width:0;">
            <h2 style="margin:0 0 12px; font-size:1.05rem;"><?= $editing ? 'Edit Weekly Quiz #' . (int)$editing['id'] : 'Create Weekly Quiz Draft' ?></h2>
            <form method="post" action="/admin/weekly-quizzes<?= $editing ? '?edit=' . (int)$editing['id'] : '' ?>">
                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                <input type="hidden" name="id" value="<?= $editing ? (int)$editing['id'] : 0 ?>">

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:10px;">
                    <div>
                        <label style="font-size:12px; font-weight:700;">Competition Week (YYYY-Www) *</label>
                        <input type="text" name="week_key" required class="form-control" value="<?= Helper::e((string)($editing['week_key'] ?? date('o-\WW'))) ?>">
                    </div>
                    <div>
                        <label style="font-size:12px; font-weight:700;">Required Questions *</label>
                        <input type="number" name="required_question_count" min="1" max="100" required class="form-control" value="<?= (int)($editing['required_question_count'] ?? 10) ?>">
                    </div>
                </div>
                <div style="margin-bottom:10px;">
                    <label style="font-size:12px; font-weight:700;">Title *</label>
                    <input type="text" name="title" required class="form-control" value="<?= Helper::e((string)($editing['title'] ?? '')) ?>" placeholder="e.g. AIQC 2027 Week 1 Official Quiz">
                </div>
                <div style="margin-bottom:10px;">
                    <label style="font-size:12px; font-weight:700;">Description</label>
                    <textarea name="description" rows="2" class="form-control"><?= Helper::e((string)($editing['description'] ?? '')) ?></textarea>
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:12px;">
                    <div>
                        <label style="font-size:12px; font-weight:700;">Available From</label>
                        <input type="text" name="available_from" class="form-control" value="<?= Helper::e((string)($editing['available_from'] ?? '')) ?>" placeholder="YYYY-MM-DD HH:MM:SS">
                    </div>
                    <div>
                        <label style="font-size:12px; font-weight:700;">Available Until</label>
                        <input type="text" name="available_until" class="form-control" value="<?= Helper::e((string)($editing['available_until'] ?? '')) ?>" placeholder="YYYY-MM-DD HH:MM:SS">
                    </div>
                </div>

                <div style="margin-bottom:12px;">
                    <label style="font-size:12px; font-weight:700; display:block; margin-bottom:6px;">Select Questions (Active-course questions are marked and blocked from publishing):</label>
                    <div style="max-height:260px; overflow-y:auto; border:1px solid var(--il-border,#E5E7EB); border-radius:8px; padding:8px; font-size:12px;">
                        <?php foreach ($diag['questions'] as $q):
                            $checked = in_array((int)$q['id'], $selectedIds, true);
                            $elig = $q['eligibility'];
                            $badgeCol = $elig === 'excluded_active_course' ? '#DC2626' : ($elig === 'eligible_expired_course' ? '#4F46E5' : ($elig === 'eligible' ? '#059669' : '#6B7280'));
                        ?>
                            <label style="display:flex; gap:8px; align-items:flex-start; padding:6px 4px; border-bottom:1px solid var(--il-border,#F3F4F6);">
                                <input type="checkbox" name="question_ids[]" value="<?= (int)$q['id'] ?>" <?= $checked ? 'checked' : '' ?>>
                                <span>
                                    <strong>#<?= (int)$q['id'] ?>:</strong> <?= Helper::e(mb_strimwidth((string)$q['question_text'], 0, 110, '...')) ?><br>
                                    <span style="color:<?= $badgeCol ?>; font-weight:600;"><?= Helper::e((string)$q['reason']) ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <?php if ($editing && $editing['status'] === 'published' && (int)$editing['attempt_started_count'] > 0): ?>
                    <div style="margin-bottom:10px;">
                        <label style="font-size:12px; font-weight:700; color:#991B1B;">Controlled Correction Reason (Attempts have started)</label>
                        <input type="text" name="correction_reason" class="form-control" placeholder="Mandatory audit reason to update published questions">
                    </div>
                    <button type="submit" name="action" value="correct_weekly" class="btn btn-primary btn-sm">Apply Audited Correction</button>
                <?php else: ?>
                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                        <button type="submit" name="action" value="save_draft" class="btn btn-primary btn-sm">Save Draft</button>
                        <?php if ($editing && $editing['status'] !== 'published'): ?>
                            <input type="hidden" name="weekly_quiz_id" value="<?= (int)$editing['id'] ?>">
                            <button type="submit" name="action" value="publish_weekly" class="btn btn-sm btn-outline" style="color:#059669; border-color:#6EE7B7;">Publish Weekly Quiz</button>
                        <?php elseif ($editing && $editing['status'] === 'published'): ?>
                            <input type="hidden" name="weekly_quiz_id" value="<?= (int)$editing['id'] ?>">
                            <button type="submit" name="action" value="unpublish_weekly" class="btn btn-sm btn-outline">Unpublish</button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </form>
        </div>
    </div>
</div>
<?php require Helper::view('layouts/footer.php'); ?>
