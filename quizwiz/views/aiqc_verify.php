<?php
declare(strict_types=1);

use App\AiqcVerification;
use App\Auth;
use App\Database;
use App\Helper;
use App\Session;

Auth::requireRole('student');
$user      = Auth::user();
$studentId = (int)$user['id'];
$schoolId  = !empty($user['school_id']) ? (int)$user['school_id'] : null;
$db        = Database::connect();
AiqcVerification::ensureTables($db);

$flashOk  = Session::flash('success');
$flashErr = Session::flash('error');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_aiqc') {
    if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        $flashErr = 'Invalid security token. Please refresh and try again.';
    } else {
        try {
            AiqcVerification::submitVerification($db, $studentId, $schoolId, $_POST, $_FILES['receipt_file'] ?? null);
            Session::flash('success', 'Your AIQC 2027 purchase verification has been submitted for manual administrator review.');
            Helper::redirect('/all-india-quiz-championship-2027/verify-purchase');
        } catch (\Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
}

$detail      = AiqcVerification::getStudentVerification($db, $studentId);
$ver         = $detail['verification'] ?? null;
$docs        = $detail['documents'] ?? [];
$history     = $detail['history'] ?? [];
$status      = $ver ? (string)$ver['status'] : 'not_submitted';
$statusMeta  = AiqcVerification::statusMeta($status);
$summary     = AiqcVerification::getStudentChampionshipSummary($db, $studentId);
$canEdit     = in_array($status, ['not_submitted', 'pending_review', 'additional_info_required', 'rejected'], true);

$pageTitle = 'AIQC 2027 Purchase Verification — QuizWiz';
require Helper::view('layouts/header.php');
?>
<div style="max-width:960px; margin:0 auto; padding:24px 16px 48px;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px;">
        <div>
            <div style="font-size:11px; font-weight:800; color:#EA580C; text-transform:uppercase;">🏆 All India Quiz Championship 2027</div>
            <h1 style="margin:4px 0 0; font-size:1.5rem;">AIQC Purchase Verification</h1>
            <p class="muted" style="margin:4px 0 0; font-size:0.9rem;">AIQC and QuizWiz are separate platforms. Submit your AIQC purchase details for manual admin verification to unlock official 2027 championship points.</p>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="/dashboard" class="btn btn-sm btn-ghost">← Dashboard</a>
            <a href="/daily-quiz?mode=daily" class="btn btn-sm btn-outline">⚡ Daily Quiz</a>
            <a href="/daily-quiz?mode=weekly" class="btn btn-sm btn-outline">📅 Weekly Quiz</a>
        </div>
    </div>

    <?php if ($flashOk): ?><div class="card" style="padding:12px 16px; margin-bottom:14px; background:#ECFDF5; color:#065F46; border-left:4px solid #10B981;"><?= Helper::e($flashOk) ?></div><?php endif; ?>
    <?php if ($flashErr): ?><div class="card" style="padding:12px 16px; margin-bottom:14px; background:#FEF2F2; color:#991B1B; border-left:4px solid #EF4444;"><?= Helper::e($flashErr) ?></div><?php endif; ?>

    <!-- Current Status Card -->
    <div class="card" style="padding:20px; margin-bottom:18px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px;">
        <div>
            <div class="muted" style="font-size:12px; font-weight:700; text-transform:uppercase;">Current Verification Status</div>
            <div style="margin-top:6px; display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <span style="display:inline-block; padding:5px 12px; border-radius:999px; font-size:13px; font-weight:700; background:<?= Helper::e($statusMeta['bg']) ?>; color:<?= Helper::e($statusMeta['text']) ?>;">
                    <?= Helper::e($statusMeta['label']) ?>
                </span>
                <?php if ($summary['eligible']): ?>
                    <span style="font-size:13px; font-weight:700; color:#065F46;">✓ Official Points: <?= (int)$summary['total_points'] ?> · Accuracy: <?= Helper::e((string)$summary['overall_accuracy']) ?>%</span>
                <?php else: ?>
                    <span class="muted" style="font-size:13px;">You can play Daily &amp; Weekly quizzes in free practice mode until manually approved.</span>
                <?php endif; ?>
            </div>
            <?php if ($ver && !empty($ver['decision_reason'])): ?>
                <div style="margin-top:10px; padding:10px 12px; background:#FFFBEB; border:1px solid #FDE68A; border-radius:8px; font-size:13px; color:#92400E;">
                    <strong>Administrator Note:</strong> <?= Helper::e((string)$ver['decision_reason']) ?>
                </div>
            <?php endif; ?>
        </div>
        <div style="text-align:right; max-width:100%; overflow-wrap:anywhere;">
            <div class="muted" style="font-size:12px;">QuizWiz Account</div>
            <div style="font-weight:700; font-size:14px; word-break:break-word;"><?= Helper::e((string)$user['email']) ?></div>
        </div>
    </div>

    <!-- Submission / Resubmission Form -->
    <?php if ($canEdit): ?>
        <form method="post" action="/all-india-quiz-championship-2027/verify-purchase" enctype="multipart/form-data" class="card" style="padding:22px; margin-bottom:18px;">
            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
            <input type="hidden" name="action" value="submit_aiqc">
            <h2 style="margin:0 0 14px; font-size:1.1rem;"><?= $ver ? 'Update / Resubmit AIQC Purchase Details' : 'Submit AIQC Purchase Details' ?></h2>

            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(250px,1fr)); gap:14px;">
                <div>
                    <label style="display:block; font-size:13px; font-weight:600; margin-bottom:4px;">Full Name (used in AIQC) *</label>
                    <input type="text" name="full_name" required class="form-control" value="<?= Helper::e((string)($_POST['full_name'] ?? $ver['full_name'] ?? '')) ?>" placeholder="As registered on AIQC">
                </div>
                <div>
                    <label style="display:block; font-size:13px; font-weight:600; margin-bottom:4px;">AIQC Registration ID *</label>
                    <input type="text" name="aiqc_registration_id" required class="form-control" value="<?= Helper::e((string)($_POST['aiqc_registration_id'] ?? $ver['aiqc_registration_id'] ?? '')) ?>" placeholder="e.g. AIQC-2027-00123">
                </div>
                <div>
                    <label style="display:block; font-size:13px; font-weight:600; margin-bottom:4px;">Purchase / Order Reference *</label>
                    <input type="text" name="order_reference" required class="form-control" value="<?= Helper::e((string)($_POST['order_reference'] ?? $ver['order_reference'] ?? '')) ?>" placeholder="e.g. ORD-987654">
                </div>
                <div>
                    <label style="display:block; font-size:13px; font-weight:600; margin-bottom:4px;">Purchase Date *</label>
                    <input type="date" name="purchase_date" required class="form-control" value="<?= Helper::e((string)($_POST['purchase_date'] ?? $ver['purchase_date'] ?? '')) ?>">
                </div>
                <div>
                    <label style="display:block; font-size:13px; font-weight:600; margin-bottom:4px;">AIQC Registered Email</label>
                    <input type="email" name="aiqc_email" class="form-control" value="<?= Helper::e((string)($_POST['aiqc_email'] ?? $ver['aiqc_email'] ?? '')) ?>" placeholder="Optional if same">
                </div>
                <div>
                    <label style="display:block; font-size:13px; font-weight:600; margin-bottom:4px;">AIQC Registered Mobile</label>
                    <input type="text" name="aiqc_mobile" class="form-control" value="<?= Helper::e((string)($_POST['aiqc_mobile'] ?? $ver['aiqc_mobile'] ?? '')) ?>" placeholder="+91 ...">
                </div>
            </div>

            <div style="margin-top:14px;">
                <label style="display:block; font-size:13px; font-weight:600; margin-bottom:4px;">Purchase Receipt / Screenshot (JPG, JPEG, PNG, PDF · max 10 MB) <?= $ver ? '' : '*' ?></label>
                <input type="file" name="receipt_file" accept=".jpg,.jpeg,.png,.pdf" <?= $ver ? '' : 'required' ?> class="form-control">
            </div>

            <div style="margin-top:14px;">
                <label style="display:block; font-size:13px; font-weight:600; margin-bottom:4px;">Additional Remarks</label>
                <textarea name="remarks" rows="3" class="form-control" placeholder="Any payment details or notes for the verifying administrator"><?= Helper::e((string)($_POST['remarks'] ?? $ver['remarks'] ?? '')) ?></textarea>
            </div>

            <div style="margin-top:16px; display:flex; justify-content:flex-end;">
                <button type="submit" class="btn btn-primary">Submit for Manual Verification</button>
            </div>
        </form>
    <?php endif; ?>

    <!-- Uploaded Documents & Verification History -->
    <?php if ($ver): ?>
        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(300px,1fr)); gap:16px;">
            <div class="card" style="padding:18px;">
                <h3 style="margin:0 0 10px; font-size:1rem;">Uploaded Evidence (<?= count($docs) ?>)</h3>
                <?php if (empty($docs)): ?>
                    <p class="muted" style="font-size:13px;">No documents uploaded.</p>
                <?php else: ?>
                    <ul style="margin:0; padding-left:18px; font-size:13px;">
                        <?php foreach ($docs as $d): ?>
                            <li style="margin-bottom:6px;">
                                <a href="/all-india-quiz-championship-2027/document?id=<?= (int)$d['id'] ?>" target="_blank" rel="noopener">
                                    <?= Helper::e((string)$d['original_name']) ?>
                                </a>
                                <span class="muted">(<?= (int)round(((int)$d['file_size']) / 1024) ?> KB · <?= Helper::e((string)$d['created_at']) ?>)</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <div class="card" style="padding:18px;">
                <h3 style="margin:0 0 10px; font-size:1rem;">Verification History</h3>
                <?php if (empty($history)): ?>
                    <p class="muted" style="font-size:13px;">No history recorded yet.</p>
                <?php else: ?>
                    <ul style="margin:0; padding-left:18px; font-size:13px;">
                        <?php foreach ($history as $h): ?>
                            <li style="margin-bottom:8px;">
                                <strong><?= Helper::e(ucwords(str_replace('_', ' ', (string)$h['to_status']))) ?></strong>
                                <span class="muted">· <?= Helper::e((string)$h['created_at']) ?></span>
                                <?php if (!empty($h['notes'])): ?><div class="muted"><?= Helper::e((string)$h['notes']) ?></div><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php require Helper::view('layouts/footer.php'); ?>
