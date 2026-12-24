<?php
use App\Auth;
use App\Helper;
use App\DoubtFeed;
use App\Database;
use App\Session;

Auth::requireLogin();
$user = Auth::user();
$role = Auth::role();
$userId = (int)$user['id'];

$targetStudentId = $userId;
$db = Database::connect();
if (!empty($_GET['student_id']) && in_array($role, ['admin', 'teacher', 'parent'], true)) {
    $reqId = (int)$_GET['student_id'];
    if (Auth::isSuperAdmin()) {
        $targetStudentId = $reqId;
    } elseif ($role === 'parent') {
        $chk = $db->prepare("SELECT 1 FROM student_parents sp JOIN parents p ON p.id=sp.parent_id WHERE p.user_id = ? AND sp.student_user_id = ? LIMIT 1");
        $chk->execute([$userId, $reqId]);
        if ($chk->fetch()) $targetStudentId = $reqId;
    } elseif (!empty($user['school_id'])) {
        $chk = $db->prepare("SELECT 1 FROM users WHERE id = ? AND role = 'student' AND school_id = ? LIMIT 1");
        $chk->execute([$reqId, (int)$user['school_id']]);
        if ($chk->fetch()) $targetStudentId = $reqId;
    }
}

$statusFilter = $_GET['status'] ?? '';
$doubts = DoubtFeed::listForStudent($targetStudentId, !empty($statusFilter) ? ['status' => $statusFilter] : []);
$stats = DoubtFeed::getStudentStats($targetStudentId);

// Fetch lessons available for this student so they can ask a new doubt
$lessons = [];
$teachers = [];
try {
    $lSchoolId = !empty($user['school_id']) ? (int)$user['school_id'] : 0;
    $lq = $db->prepare("
        SELECT l.id, l.title, s.name as subject_name 
        FROM lessons l
        LEFT JOIN subjects s ON s.id = l.subject_id
        WHERE l.published = 1 AND (l.school_id IS NULL OR l.school_id = ?)
        ORDER BY l.title ASC
        LIMIT 100
    ");
    $lq->execute([$lSchoolId]);
    $lessons = $lq->fetchAll();

    $tSchoolId = $user['school_id'] ?? null;
    if ($tSchoolId) {
        $tStmt = $db->prepare("
            SELECT u.id, t.full_name, t.expert_field 
            FROM users u
            JOIN teachers t ON t.user_id = u.id
            WHERE u.school_id = ? AND u.role = 'teacher' AND u.status = 'active'
            ORDER BY t.full_name ASC
        ");
        $tStmt->execute([$tSchoolId]);
        $teachers = $tStmt->fetchAll();
    } else {
        $teachers = $db->query("
            SELECT u.id, t.full_name, t.expert_field 
            FROM users u
            JOIN teachers t ON t.user_id = u.id
            WHERE u.role = 'teacher' AND u.status = 'active'
            ORDER BY t.full_name ASC
        ")->fetchAll();
    }
} catch (\Throwable $e) {}

$pageTitle = 'My Doubts & Questions — Infinity Learning';
require \App\Helper::view('layouts/header.php');
?>
<section class="section-sm">
    <div class="container-narrow">
        <!-- HEADER -->
        <div class="dashboard-header" style="flex-wrap:wrap; gap:1rem;">
            <div>
                <a href="/student?id=<?= $targetStudentId ?>" class="back-link">← Student Profile</a>
                <h1 style="margin:0.25rem 0 0; font-size:1.5rem;">💬 Student Doubt & Q&A Portal</h1>
                <p style="color:var(--il-muted); font-size:0.875rem; margin:0.25rem 0 0;">
                    Ask questions, get verified answers from your teachers, and track your resolved doubts.
                </p>
            </div>
            <div style="display:flex; gap:0.6rem; align-items:center; flex-wrap:wrap;">
                <button type="button" class="btn btn-primary btn-sm" onclick="toggleAskModal()" style="font-weight:700;">
                    ➕ Ask a New Doubt
                </button>
                <a href="/dashboard" class="btn btn-secondary btn-sm">Dashboard</a>
            </div>
        </div>

        <?php if ($flash = Session::flash('success')): ?>
            <div class="alert alert-success mt-2" style="padding:0.75rem 1rem; border-radius:var(--r-md); margin-bottom:1rem;">
                <?= Helper::e($flash) ?>
            </div>
        <?php endif; ?>
        <?php if ($err = Session::flash('error')): ?>
            <div class="alert alert-danger mt-2" style="padding:0.75rem 1rem; border-radius:var(--r-md); margin-bottom:1rem;">
                <?= Helper::e($err) ?>
            </div>
        <?php endif; ?>

        <!-- STAT TILES -->
        <div class="grid grid-3 mt-3 mb-4">
            <div class="stat">
                <span class="ico">❓</span>
                <span class="n" style="font-size:1.5rem; font-weight:800;"><?= $stats['total'] ?></span>
                <span class="l">Total Doubts Asked</span>
            </div>
            <div class="stat" style="border-left-color:#10b981;">
                <span class="ico">✅</span>
                <span class="n" style="font-size:1.5rem; font-weight:800; color:#10b981;"><?= $stats['answered'] ?></span>
                <span class="l">Answered by Teachers</span>
            </div>
            <div class="stat" style="border-left-color:#f59e0b;">
                <span class="ico">⏳</span>
                <span class="n" style="font-size:1.5rem; font-weight:800; color:#f59e0b;"><?= $stats['open'] ?></span>
                <span class="l">Awaiting Teacher</span>
            </div>
        </div>

        <!-- ASK A DOUBT CARD / FORM -->
        <div id="askDoubtCard" class="card mb-4" style="border:1px solid var(--il-primary); display:none; background:var(--surface-0); border-radius:var(--r-lg); padding:1.25rem;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.875rem;">
                <h3 style="margin:0; font-size:1.125rem;">💡 Post a Doubt to Your Teachers</h3>
                <button type="button" onclick="toggleAskModal()" class="btn btn-ghost btn-sm" style="font-size:1rem; padding:0.15rem 0.5rem;">✕</button>
            </div>
            <form action="/lesson-doubt-handler.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                <input type="hidden" name="action" value="ask">
                <input type="hidden" name="redirect" value="/student/doubts">

                <div class="form-group mb-3">
                    <label style="font-weight:700; font-size:0.8125rem; display:block; margin-bottom:0.35rem;">Select Lesson / Subject <span style="color:#ef4444;">*</span></label>
                    <select name="lesson_id" class="input form-control" required style="width:100%;">
                        <option value="">-- Choose Lesson --</option>
                        <?php foreach ($lessons as $l): ?>
                            <option value="<?= (int)$l['id'] ?>">
                                <?= Helper::e($l['subject_name'] ? "[{$l['subject_name']}] " : "") . Helper::e($l['title']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group mb-3">
                    <label style="font-weight:700; font-size:0.8125rem; display:block; margin-bottom:0.35rem;">Select Teacher (Optional)</label>
                    <select name="teacher_user_id" class="input form-control" style="width:100%;">
                        <option value="">-- Any Available Faculty / Open to All Teachers --</option>
                        <?php foreach ($teachers as $tc): ?>
                            <option value="<?= (int)$tc['id'] ?>">
                                👨‍🏫 <?= Helper::e($tc['full_name'] ?: 'Teacher') ?><?= !empty($tc['expert_field']) ? ' (' . Helper::e($tc['expert_field']) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small class="muted" style="font-size:0.72rem;">Direct your question to a specific teacher, or leave open for any teacher to answer.</small>
                </div>

                <div class="form-group mb-3">
                    <label style="font-weight:700; font-size:0.8125rem; display:block; margin-bottom:0.35rem;">Question Title <span style="color:#ef4444;">*</span></label>
                    <input type="text" name="title" class="input form-control" placeholder="e.g. How to solve question 4 from Chapter 2 trigonometry?" required style="width:100%;">
                </div>

                <div class="form-group mb-3">
                    <label style="font-weight:700; font-size:0.8125rem; display:block; margin-bottom:0.35rem;">Detailed Explanation / What step are you stuck on? <span style="color:#ef4444;">*</span></label>
                    <textarea name="body" class="input form-control" rows="4" placeholder="Explain your doubt in detail so your teachers can give you a clear, step-by-step solution..." required style="width:100%;"></textarea>
                </div>

                <div class="form-group mb-3">
                    <label style="font-weight:700; font-size:0.8125rem; display:block; margin-bottom:0.35rem;">Attach Photo or Diagram (Optional)</label>
                    <input type="file" name="attachment" accept="image/*" class="input form-control" style="width:100%; padding:0.4rem;">
                    <small class="muted">Upload screenshot, textbook snippet, or photo of your rough calculation (PNG, JPG, WebP).</small>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:16px;">
                    <button type="button" onclick="toggleAskModal()" class="btn btn-secondary btn-sm">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm" style="font-weight:700; padding:8px 18px;">🚀 Post Doubt</button>
                </div>
            </form>
        </div>

        <!-- FILTER TABS -->
        <div class="card mb-3" style="padding:12px 18px; border-radius:12px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div style="display:flex; gap:8px;">
                    <a href="/student/doubts" class="btn btn-sm <?= empty($statusFilter) ? 'btn-primary' : 'btn-ghost' ?>">
                        All Doubts (<?= $stats['total'] ?>)
                    </a>
                    <a href="/student/doubts?status=answered" class="btn btn-sm <?= $statusFilter === 'answered' ? 'btn-primary' : 'btn-ghost' ?>">
                        ✅ Answered (<?= $stats['answered'] ?>)
                    </a>
                    <a href="/student/doubts?status=open" class="btn btn-sm <?= $statusFilter === 'open' ? 'btn-primary' : 'btn-ghost' ?>">
                        ⏳ Awaiting Answer (<?= $stats['open'] ?>)
                    </a>
                </div>
                <div>
                    <span class="muted" style="font-size:12px;">Questions asked by you across all lessons</span>
                </div>
            </div>
        </div>

        <!-- DOUBTS LIST -->
        <?php if (empty($doubts)): ?>
            <div class="card text-center py-5" style="border-radius:14px; background:var(--surface-0);">
                <span style="font-size:46px;">💡</span>
                <h3 style="margin:12px 0 6px;">No doubts found</h3>
                <p class="muted" style="margin:0 0 16px; font-size:14px;">
                    <?= !empty($statusFilter) ? "No doubts found matching this filter." : "You haven't asked any doubts yet. Have a question while studying? Ask your teachers now!" ?>
                </p>
                <button type="button" class="btn btn-primary btn-sm" onclick="toggleAskModal()" style="font-weight:700;">
                    ➕ Ask Your First Doubt
                </button>
            </div>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:16px;">
                <?php foreach ($doubts as $d): ?>
                    <div class="card" style="padding:20px; border-radius:14px; border-left: 4px solid <?= $d['status'] === 'answered' ? '#10b981' : '#f59e0b' ?>;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap;">
                            <div style="flex:1;">
                                <div style="display:flex; align-items:center; gap:8px; margin-bottom:6px; flex-wrap:wrap;">
                                    <?php if (!empty($d['subject_name'])): ?>
                                        <span class="badge badge-brand" style="font-size:11px;"><?= Helper::e($d['subject_name']) ?></span>
                                    <?php endif; ?>
                                    <span class="badge badge-primary" style="font-size:11px;">📖 <?= Helper::e($d['lesson_title']) ?></span>
                                    <span class="muted" style="font-size:12px;">· Asked on <?= date('d M Y, h:i A', strtotime($d['created_at'])) ?></span>
                                </div>
                                <h3 style="margin:6px 0 8px; font-size:17px; color:var(--il-text);"><?= Helper::e($d['title']) ?></h3>
                                <div style="font-size:14px; color:var(--il-text); line-height:1.5;">
                                    <?= nl2br(Helper::e($d['body'])) ?>
                                </div>
                                <?php if (!empty($d['attachment_url'])): ?>
                                    <div style="margin-top:12px;">
                                        <a href="<?= Helper::e($d['attachment_url']) ?>" target="_blank" style="display:inline-block; border-radius:8px; overflow:hidden; border:1px solid var(--il-border);">
                                            <img src="<?= Helper::e($d['attachment_url']) ?>" alt="Doubt attachment" style="max-height:160px; max-width:100%; object-fit:contain; display:block;">
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php 
                            $hasAiAnswer = !empty(array_filter($d['replies'] ?? [], fn($r) => !empty($r['is_ai']) || ($r['user_role'] ?? '') === 'ai' || strpos($r['reply_text'] ?? '', '<!-- AI_ANSWER -->') !== false));
                            $hasTeacherAnswer = !empty(array_filter($d['replies'] ?? [], fn($r) => (!empty($r['is_teacher_endorsed']) || ($r['user_role'] ?? '') === 'teacher') && empty($r['is_ai']) && ($r['user_role'] ?? '') !== 'ai' && strpos($r['reply_text'] ?? '', '<!-- AI_ANSWER -->') === false));
                            ?>
                            <div style="display:flex; flex-direction:column; align-items:flex-end; gap:6px;">
                                <?php if ($hasTeacherAnswer): ?>
                                    <span class="badge badge-success" style="font-size:12px; padding:4px 10px;">✅ Teacher Answered</span>
                                <?php elseif ($hasAiAnswer): ?>
                                    <span class="badge" style="background:rgba(99,102,241,0.15); color:#6366f1; border:1px solid rgba(99,102,241,0.3); font-size:12px; padding:4px 10px; font-weight:700;">
                                        🤖 AI Answered
                                    </span>
                                <?php else: ?>
                                    <span class="badge badge-warning" style="font-size:12px; padding:4px 10px;">⏳ Awaiting Answer</span>
                                <?php endif; ?>

                                <?php if (!$hasAiAnswer): ?>
                                    <form action="/lesson-doubt-handler.php" method="POST" style="margin-top:4px;">
                                        <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                        <input type="hidden" name="action" value="ask_ai">
                                        <input type="hidden" name="doubt_id" value="<?= (int)$d['id'] ?>">
                                        <input type="hidden" name="redirect" value="/student/doubts">
                                        <button type="submit" class="btn btn-ghost btn-sm" style="color:#6366f1; font-weight:700; font-size:11.5px; padding:3px 8px; border:1px solid rgba(99,102,241,0.25); border-radius:6px;">
                                            🤖 Ask AI to Answer
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- REPLIES & TEACHER EXPLANATIONS -->
                        <?php if (!empty($d['replies'])): ?>
                            <div style="margin-top:18px; padding-top:14px; border-top:1px dashed var(--il-border); display:flex; flex-direction:column; gap:12px;">
                                <div style="font-size:12px; font-weight:700; color:var(--il-muted); text-transform:uppercase; letter-spacing:0.04em;">
                                    Answers & Discussion (<?= count($d['replies']) ?>)
                                </div>
                                <?php foreach ($d['replies'] as $rep): ?>
                                    <?php 
                                    $isAiReply = (!empty($rep['is_ai']) || ($rep['user_role'] ?? '') === 'ai' || strpos($rep['reply_text'] ?? '', '<!-- AI_ANSWER -->') !== false);
                                    $isTeacherReply = (!$isAiReply && (!empty($rep['is_teacher_endorsed']) || ($rep['user_role'] ?? '') === 'teacher'));
                                    $cleanText = str_replace(['<!-- AI_ANSWER -->', '[AI_GENERATED]'], '', $rep['reply_text'] ?? '');
                                    ?>
                                    <div style="background:<?= $isAiReply ? 'rgba(99,102,241,0.03)' : ($isTeacherReply ? 'rgba(16,185,129,0.04)' : 'var(--surface-1)') ?>; padding:12px 14px; border-radius:10px; border:1px solid <?= $isAiReply ? 'rgba(99,102,241,0.3)' : ($isTeacherReply ? 'rgba(16,185,129,0.35)' : 'var(--il-border)') ?>; position:relative;">
                                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                                            <div style="display:flex; align-items:center; gap:8px;">
                                                <?php if ($isAiReply): ?>
                                                    <span style="font-size:16px;">🤖</span>
                                                    <strong style="font-size:13px; color:var(--il-text);">Infinity AI Tutor</strong>
                                                <?php else: ?>
                                                    <strong style="font-size:13px; color:var(--il-text);"><?= Helper::e($rep['author_name']) ?></strong>
                                                    <?php if ($isTeacherReply): ?>
                                                        <span class="badge badge-success" style="font-size:10px; padding:2px 6px;">⭐ Verified Teacher Answer</span>
                                                    <?php elseif (($rep['user_role'] ?? '') === 'student'): ?>
                                                        <span class="pill" style="font-size:10px; padding:2px 6px;">You / Student</span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                            <div style="display:flex; align-items:center; gap:8px;">
                                                <?php if ($isAiReply): ?>
                                                    <span class="badge" style="background:linear-gradient(135deg, #6366f1, #8b5cf6); color:#fff; font-size:10px; font-weight:700; padding:2px 8px; border-radius:999px; display:inline-flex; align-items:center; gap:4px; box-shadow:0 1px 3px rgba(99,102,241,0.25); text-transform:uppercase; letter-spacing:0.04em;">
                                                        ✨ Generated by AI
                                                    </span>
                                                <?php endif; ?>
                                                <span class="muted" style="font-size:11px;"><?= date('d M, h:i A', strtotime($rep['created_at'])) ?></span>
                                            </div>
                                        </div>
                                        <div style="font-size:13px; color:var(--il-text); line-height:1.5;">
                                            <?= nl2br(Helper::e(trim($cleanText))) ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div style="margin-top:14px; padding:10px 14px; background:var(--surface-2); border-radius:8px; font-size:12px; color:var(--il-muted);">
                                ⏳ Your question is in the teacher review queue. You will see teacher responses here once answered.
                            </div>
                        <?php endif; ?>

                        <!-- REPLY / FOLLOW-UP BOX -->
                        <div style="margin-top:14px; padding-top:12px; border-top:1px solid var(--il-border);">
                            <form action="/lesson-doubt-handler.php" method="POST" style="display:flex; gap:8px; align-items:center;">
                                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                <input type="hidden" name="action" value="reply">
                                <input type="hidden" name="doubt_id" value="<?= (int)$d['id'] ?>">
                                <input type="hidden" name="redirect" value="/student/doubts">
                                <input type="text" name="reply_text" class="input form-control" placeholder="Ask a follow-up or reply to teacher..." required style="flex:1; font-size:13px;">
                                <button type="submit" class="btn btn-secondary btn-sm" style="white-space:nowrap; font-weight:600;">Reply</button>
                                <a href="/lesson?id=<?= (int)$d['lesson_id'] ?>#lesson-doubts-section" class="btn btn-ghost btn-sm" target="_blank" title="View in lesson page">Open Lesson →</a>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<script>
function toggleAskModal() {
    const el = document.getElementById('askDoubtCard');
    if (!el) return;
    if (el.style.display === 'none' || el.style.display === '') {
        el.style.display = 'block';
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    } else {
        el.style.display = 'none';
    }
}
</script>

<?php require \App\Helper::view('layouts/footer.php'); ?>
