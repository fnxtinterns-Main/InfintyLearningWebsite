<?php
declare(strict_types=1);

use App\AiqcCourseManager;
use App\Auth;
use App\Database;
use App\Helper;
use App\PurchaseReceipt;
use App\Session;

Auth::requireRole('admin');
$user    = Auth::user();
$adminId = (int)$user['id'];
$db      = Database::connect();
$hier    = AiqcCourseManager::ensureHierarchy($db);

$flashOk  = Session::flash('success');
$flashErr = Session::flash('error');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        http_response_code(403);
        $flashErr = 'Invalid security token.';
    } else {
        $op = trim((string)($_POST['action'] ?? ''));
        try {
            if ($op === 'add_classplus') {
                $verifyNow = !empty($_POST['verify_immediately']);
                $created = AiqcCourseManager::recordClassplusPurchase($db, $adminId, $_POST, $_FILES['evidence_file'] ?? null, $verifyNow);
                Session::flash('success', "QUIZWIZ Application purchase #{$created['id']} ({$created['external_order_id']}) recorded" . ($verifyNow ? ' and verified.' : ' (pending verification).'));
                Helper::redirect('/admin/course-purchases');
            } elseif ($op === 'verify_classplus') {
                $pid = (int)($_POST['purchase_id'] ?? 0);
                $dec = (string)($_POST['decision'] ?? '');
                $rsn = (string)($_POST['reason'] ?? '');
                AiqcCourseManager::verifyClassplusPurchase($db, $pid, $adminId, $dec, $rsn);
                Session::flash('success', "Purchase #{$pid} updated ({$dec}).");
                Helper::redirect('/admin/course-purchases?view=' . $pid);
            } elseif ($op === 'resend_receipt' || $op === 'resend_student_receipt') {
                $pid = (int)($_POST['purchase_id'] ?? 0);
                $ok = PurchaseReceipt::sendEmailReceipt($db, $pid, true, [], false);
                Session::flash($ok ? 'success' : 'error', $ok ? "Student receipt email resent for purchase #{$pid}." : "Student email send failed for purchase #{$pid}.");
                Helper::redirect('/admin/course-purchases?view=' . $pid);
            } elseif ($op === 'resend_admin_copy') {
                $pid = (int)($_POST['purchase_id'] ?? 0);
                $ok = PurchaseReceipt::sendAdminReceiptCopy($db, $pid, true);
                Session::flash($ok ? 'success' : 'error', $ok ? "Admin/accounts receipt copy sent for purchase #{$pid}." : "Admin receipt copy failed or skipped for purchase #{$pid}.");
                Helper::redirect('/admin/course-purchases?view=' . $pid);
            } elseif ($op === 'refund_cancel') {
                $pid = (int)($_POST['purchase_id'] ?? 0);
                $nst = (string)($_POST['new_status'] ?? '');
                $rsn = (string)($_POST['reason'] ?? '');
                AiqcCourseManager::refundOrCancelPurchase($db, $pid, $adminId, $nst, $rsn);
                Session::flash('success', "Purchase #{$pid} marked {$nst}.");
                Helper::redirect('/admin/course-purchases?view=' . $pid);
            } elseif ($op === 'update_pricing') {
                AiqcCourseManager::updatePricingConfig($db, $adminId, $_POST, trim((string)($_POST['reason'] ?? '')));
                Session::flash('success', 'AIQC 2027 pricing configuration updated.');
                Helper::redirect('/admin/course-purchases#pricing-controls');
            } elseif ($op === 'upload_banner') {
                $cid = (int)($_POST['course_id'] ?? 0);
                AiqcCourseManager::uploadCourseBanner($db, $cid, $adminId, $_FILES['banner_file'] ?? []);
                Session::flash('success', "Course #{$cid} banner updated.");
                Helper::redirect('/admin/course-purchases#course-banners');
            } elseif ($op === 'remove_banner') {
                $cid = (int)($_POST['course_id'] ?? 0);
                AiqcCourseManager::removeCourseBanner($db, $cid, $adminId);
                Session::flash('success', "Course #{$cid} banner removed (reverted to default).");
                Helper::redirect('/admin/course-purchases#course-banners');
            }
        } catch (\Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
}

$filters = [
    'q'                 => trim((string)($_GET['q'] ?? '')),
    'source'            => trim((string)($_GET['source'] ?? '')),
    'payment_status'    => trim((string)($_GET['payment_status'] ?? '')),
    'enrollment_status' => trim((string)($_GET['enrollment_status'] ?? '')),
    'course_id'         => (int)($_GET['course_id'] ?? 0),
    'date_from'         => trim((string)($_GET['date_from'] ?? '')),
    'date_to'           => trim((string)($_GET['date_to'] ?? '')),
];
$purchases = AiqcCourseManager::listPurchases($db, $filters);

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="course_purchases_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Receipt No', 'Student', 'Email', 'Course', 'Type', 'Source', 'External Order ID', 'Amount', 'Payment Status', 'Verification Status', 'Enrollment Status', 'Email Status', 'Purchased At']);
    foreach ($purchases as $r) {
        fputcsv($out, [
            $r['id'], $r['receipt_number'], $r['student_name'], $r['student_email'], $r['course_name'],
            $r['purchase_type'], $r['payment_source'], $r['external_order_id'], $r['final_amount'],
            $r['payment_status'], $r['verification_status'], $r['enrollment_status'], $r['email_status'], $r['purchased_at'],
        ]);
    }
    fclose($out);
    exit;
}

$courses  = $db->query("SELECT id, title, course_kind, banner_storage_path FROM aiverse_courses ORDER BY FIELD(course_kind,'aiqc_annual','aiqc_monthly','regular'), aiqc_month_number ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
$students = $db->query("SELECT u.id, u.email, COALESCE(NULLIF(s.full_name,''), u.email) AS full_name FROM users u LEFT JOIN students s ON s.user_id = u.id WHERE u.role = 'student' ORDER BY u.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
$promo = AiqcCourseManager::getPromoStatus($db);
$pricingAudit = AiqcCourseManager::getPricingAudit($db, 15);
$bannerHistory = AiqcCourseManager::getBannerHistory($db, 20);
$aiqcCourses = array_values(array_filter($courses, static fn(array $c): bool => in_array((string)$c['course_kind'], ['aiqc_annual', 'aiqc_monthly'], true)));

$viewId = (int)($_GET['view'] ?? 0);
$viewRow = null;
$viewHist = [];
if ($viewId > 0) {
    $vs = $db->prepare("SELECT * FROM course_purchases WHERE id = ? LIMIT 1");
    $vs->execute([$viewId]);
    $viewRow = $vs->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($viewRow) {
        $hs = $db->prepare("SELECT h.*, u.email AS actor_email FROM course_purchase_history h LEFT JOIN users u ON u.id = h.actor_user_id WHERE h.purchase_id = ? ORDER BY h.id DESC");
        $hs->execute([$viewId]);
        $viewHist = $hs->fetchAll(PDO::FETCH_ASSOC);
    }
}

$pageTitle = 'Admin Course Purchases & QUIZWIZ Application — Infinity Learning';
require Helper::view('layouts/header.php');
?>
<div style="max-width:1240px; margin:0 auto; padding:24px 16px 48px;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px;">
        <div>
            <div style="font-size:11px; font-weight:800; color:#4F46E5; text-transform:uppercase;">💳 Centralized Purchase &amp; Enrollment Ledger</div>
            <h1 style="margin:4px 0 0; font-size:1.5rem;">Course Purchases (Website &amp; QUIZWIZ Application)</h1>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="/admin" class="btn btn-sm btn-ghost">← Admin Dashboard</a>
            <a href="/admin/aiqc-verification" class="btn btn-sm btn-outline">🛡️ AIQC Verification</a>
            <a href="/admin/course-purchases?export=csv&<?= Helper::e(http_build_query($filters)) ?>" class="btn btn-sm btn-outline">⬇ Export CSV</a>
        </div>
    </div>

    <?php if ($flashOk): ?><div class="card" style="padding:12px 16px; margin-bottom:14px; background:#ECFDF5; color:#065F46;"><?= Helper::e($flashOk) ?></div><?php endif; ?>
    <?php if ($flashErr): ?><div class="card" style="padding:12px 16px; margin-bottom:14px; background:#FEF2F2; color:#991B1B;"><?= Helper::e($flashErr) ?></div><?php endif; ?>

    <!-- Filters -->
    <form method="get" action="/admin/course-purchases" class="card" style="padding:14px; margin-bottom:18px; display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
        <input type="text" name="q" value="<?= Helper::e($filters['q']) ?>" placeholder="Search student, email, order ID, receipt..." class="form-control" style="flex:1; min-width:190px;">
        <select name="source" class="form-control" style="max-width:180px;">
            <option value="">All Sources</option>
            <option value="website" <?= $filters['source'] === 'website' ? 'selected' : '' ?>>Infinity Learning Website</option>
            <option value="classplus" <?= $filters['source'] === 'classplus' ? 'selected' : '' ?>>QUIZWIZ Application</option>
        </select>
        <select name="payment_status" class="form-control" style="max-width:160px;">
            <option value="">All Pay Status</option>
            <?php foreach (['paid','under_review','pending','failed','refunded','partially_refunded','cancelled'] as $ps): ?>
                <option value="<?= $ps ?>" <?= $filters['payment_status'] === $ps ? 'selected' : '' ?>><?= Helper::e(ucwords(str_replace('_', ' ', $ps))) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="course_id" class="form-control" style="max-width:220px;">
            <option value="0">All Courses</option>
            <?php foreach ($courses as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $filters['course_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= Helper::e((string)$c['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    </form>

    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,360px),1fr)); gap:18px; align-items:start;">
        <!-- Purchases Table -->
        <div class="card" style="padding:16px; overflow-x:auto; min-width:0;">
            <h2 style="margin:0 0 10px; font-size:1.05rem;">Transactions (<?= count($purchases) ?>)</h2>
            <table style="width:100%; border-collapse:collapse; font-size:12px;">
                <thead><tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);"><th style="padding:6px;">Student</th><th style="padding:6px;">Course</th><th style="padding:6px;">Source / Ref</th><th style="padding:6px;">Amount</th><th style="padding:6px;">Status</th><th style="padding:6px;"></th></tr></thead>
                <tbody>
                    <?php foreach ($purchases as $p): ?>
                        <tr style="border-bottom:1px solid var(--il-border,#E5E7EB);">
                            <td style="padding:6px;"><strong><?= Helper::e((string)$p['student_name']) ?></strong><br><span class="muted"><?= Helper::e((string)$p['student_email']) ?></span></td>
                            <td style="padding:6px;"><?= Helper::e((string)$p['course_name']) ?></td>
                            <td style="padding:6px;"><strong><?= Helper::e($p['payment_source'] === 'classplus' ? 'QUIZWIZ APPLICATION' : 'WEBSITE') ?></strong><br><code><?= Helper::e((string)$p['external_order_id']) ?></code></td>
                            <td style="padding:6px;">₹<?= number_format((float)$p['final_amount'], 2) ?></td>
                            <td style="padding:6px;"><?= Helper::e($p['payment_status'] . ' / ' . $p['verification_status']) ?><br><span class="muted">Student: <?= Helper::e((string)$p['email_status']) ?> · Admin: <?= Helper::e((string)($p['admin_email_status'] ?? 'pending')) ?></span></td>
                            <td style="padding:6px;"><a href="/admin/course-purchases?view=<?= (int)$p['id'] ?>" class="btn btn-sm btn-ghost">Manage</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Right Panel: Detail or Add QUIZWIZ Application Purchase -->
        <div class="card" style="padding:18px; min-width:0;">
            <?php if ($viewRow): ?>
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
                    <h2 style="margin:0; font-size:1.05rem;">Purchase #<?= (int)$viewRow['id'] ?> (<?= Helper::e($viewRow['payment_source'] === 'classplus' ? 'QUIZWIZ APPLICATION' : 'WEBSITE') ?>)</h2>
                    <a href="/admin/course-purchases" class="btn btn-sm btn-ghost">+ Record QUIZWIZ App</a>
                </div>
                <div style="font-size:13px; margin-bottom:12px; padding:10px; background:var(--surface-2,#F9FAFB); border-radius:8px;">
                    <div><strong>Student:</strong> <?= Helper::e((string)$viewRow['student_name']) ?> (<?= Helper::e((string)$viewRow['student_email']) ?>)</div>
                    <div><strong>Course:</strong> <?= Helper::e((string)$viewRow['course_name']) ?> (<?= Helper::e((string)$viewRow['purchase_type']) ?>)</div>
                    <div><strong>Order Ref:</strong> <code><?= Helper::e((string)$viewRow['external_order_id']) ?></code> · <strong>Receipt:</strong> <?= Helper::e((string)($viewRow['receipt_number'] ?: 'Pending')) ?></div>
                    <div><strong>Status:</strong> <?= Helper::e("{$viewRow['payment_status']} / {$viewRow['verification_status']} / {$viewRow['enrollment_status']}") ?></div>
                    <div><strong>Student Email:</strong> <?= Helper::e((string)$viewRow['email_status']) ?><?= !empty($viewRow['email_sent_at']) ? ' (' . Helper::e((string)$viewRow['email_sent_at']) . ')' : '' ?><?= !empty($viewRow['email_last_error']) ? ' — ' . Helper::e((string)$viewRow['email_last_error']) : '' ?></div>
                    <div><strong>Admin Copy Email:</strong> <?= Helper::e((string)($viewRow['admin_email_status'] ?? 'pending')) ?><?= !empty($viewRow['admin_email_sent_at']) ? ' (' . Helper::e((string)$viewRow['admin_email_sent_at']) . ')' : '' ?><?= !empty($viewRow['admin_email_last_error']) ? ' — ' . Helper::e((string)$viewRow['admin_email_last_error']) : '' ?></div>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px;">
                    <?php if (!empty($viewRow['receipt_pdf_path'])): ?>
                        <a href="/purchase-receipt?id=<?= (int)$viewRow['id'] ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline">📄 View PDF Receipt</a>
                    <?php endif; ?>
                    <?php if (!empty($viewRow['evidence_path'])): ?>
                        <a href="/purchase-receipt?id=<?= (int)$viewRow['id'] ?>&type=evidence" target="_blank" rel="noopener" class="btn btn-sm btn-outline">🧾 QUIZWIZ App Evidence</a>
                    <?php endif; ?>
                    <?php if ($viewRow['payment_status'] === 'paid'): ?>
                        <form method="post" action="/admin/course-purchases?view=<?= (int)$viewRow['id'] ?>" style="display:inline;">
                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="resend_student_receipt">
                            <input type="hidden" name="purchase_id" value="<?= (int)$viewRow['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline">✉ Resend Student Receipt</button>
                        </form>
                        <form method="post" action="/admin/course-purchases?view=<?= (int)$viewRow['id'] ?>" style="display:inline;">
                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="resend_admin_copy">
                            <input type="hidden" name="purchase_id" value="<?= (int)$viewRow['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline">✉ Resend Admin Copy</button>
                        </form>
                    <?php endif; ?>
                </div>

                <?php if ($viewRow['payment_source'] === 'classplus' && $viewRow['verification_status'] === 'pending_verification'): ?>
                    <form method="post" action="/admin/course-purchases?view=<?= (int)$viewRow['id'] ?>" style="display:grid; gap:8px; margin-bottom:12px;">
                        <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                        <input type="hidden" name="action" value="verify_classplus">
                        <input type="hidden" name="purchase_id" value="<?= (int)$viewRow['id'] ?>">
                        <input type="text" name="reason" class="form-control" placeholder="Verification note / rejection reason">
                        <div style="display:flex; gap:8px;">
                            <button type="submit" name="decision" value="verify" class="btn btn-primary btn-sm" style="background:#059669; border-color:#059669;">✓ Verify &amp; Activate Enrollment</button>
                            <button type="submit" name="decision" value="reject" class="btn btn-sm btn-outline" style="color:#991B1B;">Reject</button>
                        </div>
                    </form>
                <?php endif; ?>

                <form method="post" action="/admin/course-purchases?view=<?= (int)$viewRow['id'] ?>" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:14px;">
                    <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                    <input type="hidden" name="action" value="refund_cancel">
                    <input type="hidden" name="purchase_id" value="<?= (int)$viewRow['id'] ?>">
                    <select name="new_status" class="form-control" style="max-width:160px;">
                        <option value="refunded">Refunded</option>
                        <option value="partially_refunded">Partially Refunded</option>
                        <option value="cancelled">Cancelled</option>
                    </select>
                    <input type="text" name="reason" required class="form-control" style="flex:1; min-width:140px;" placeholder="Refund / cancel reason">
                    <button type="submit" class="btn btn-sm btn-outline">Update</button>
                </form>

                <strong style="font-size:12px;">Audit History:</strong>
                <ul style="margin:6px 0 0; padding-left:18px; font-size:12px;">
                    <?php foreach ($viewHist as $h): ?>
                        <li><strong><?= Helper::e((string)$h['action']) ?></strong> (<?= Helper::e((string)$h['new_value']) ?>) · <?= Helper::e((string)$h['created_at']) ?> — <?= Helper::e((string)($h['reason'] ?? '')) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <h2 style="margin:0 0 12px; font-size:1.05rem;">Record QUIZWIZ Application Purchase (Manual)</h2>
                <form method="post" action="/admin/course-purchases" enctype="multipart/form-data" style="display:grid; gap:10px;">
                    <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                    <input type="hidden" name="action" value="add_classplus">
                    <div>
                        <label style="font-size:12px; font-weight:700;">Student *</label>
                        <select name="student_user_id" required class="form-control">
                            <option value="">Select student...</option>
                            <?php foreach ($students as $st): ?>
                                <option value="<?= (int)$st['id'] ?>"><?= Helper::e($st['full_name'] . ' (' . $st['email'] . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="font-size:12px; font-weight:700;">Course / AIQC Package *</label>
                        <select name="course_id" required class="form-control">
                            <?php foreach ($courses as $c): ?>
                                <option value="<?= (int)$c['id'] ?>"><?= Helper::e((string)$c['title']) ?> (<?= Helper::e((string)$c['course_kind']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                        <div><label style="font-size:12px; font-weight:700;">QUIZWIZ Application Order / Txn ID *</label><input type="text" name="external_order_id" required class="form-control" placeholder="e.g. PAY_UIXU0..."></div>
                        <div><label style="font-size:12px; font-weight:700;">Invoice / Gateway Ref</label><input type="text" name="gateway_reference" class="form-control" placeholder="e.g. SGDCMC-ST-..."></div>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:8px;">
                        <div><label style="font-size:12px; font-weight:700;">Base Amt (₹)</label><input type="number" step="0.01" name="amount" class="form-control" value="2000.00"></div>
                        <div><label style="font-size:12px; font-weight:700;">Discount (₹)</label><input type="number" step="0.01" name="discount" class="form-control" value="1500.00"></div>
                        <div><label style="font-size:12px; font-weight:700;">Tax / GST (₹)</label><input type="number" step="0.01" name="tax_amount" class="form-control" value="76.27"></div>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:8px;">
                        <div><label style="font-size:12px; font-weight:700;">Handling Fee (₹)</label><input type="number" step="0.01" name="handling_fee" class="form-control" value="11.63"></div>
                        <div><label style="font-size:12px; font-weight:700;">Handling GST (₹)</label><input type="number" step="0.01" name="handling_tax" class="form-control" value="2.09"></div>
                        <div><label style="font-size:12px; font-weight:700;">Final Paid (₹) *</label><input type="number" step="0.01" name="final_amount" required class="form-control" value="513.72"></div>
                    </div>
                    <div><label style="font-size:12px; font-weight:700;">Attach QUIZWIZ Application Receipt (JPG/PNG/PDF)</label><input type="file" name="evidence_file" accept=".jpg,.jpeg,.png,.pdf" class="form-control"></div>
                    <label style="display:flex; gap:8px; align-items:center; font-size:12px;"><input type="checkbox" name="verify_immediately" value="1"> Verify immediately &amp; email PDF receipt</label>
                    <button type="submit" class="btn btn-primary btn-sm">Save QUIZWIZ Application Purchase</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- AIQC 2027 PRICING CONTROLS & PROMO ALLOCATOR STATUS -->
    <div id="pricing-controls" class="card" style="padding:18px; margin-top:24px;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
            <div>
                <h2 style="margin:0; font-size:1.15rem;">AIQC 2027 Pricing &amp; First 1,000 Promotional Slot Controls</h2>
                <div class="muted" style="font-size:12px;">All checkout calculations use integer minor units (paise) + <?= number_format($promo['gst_bps'] / 100, 2) ?>% GST.</div>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <span class="badge <?= $promo['is_intro_active'] ? 'badge-success' : 'badge-warning' ?>">
                    Active Tier: <?= $promo['is_intro_active'] ? 'First 1,000 Intro (₹' . number_format($promo['active_annual_base_paise'] / 100, 0) . ' + GST)' : 'Standard Annual (₹' . number_format($promo['active_annual_base_paise'] / 100, 0) . ' + GST)' ?>
                </span>
                <span class="badge badge-info">
                    Consumed: <?= (int)$promo['consumed_intro_count'] ?> / <?= (int)$promo['promo_limit'] ?> (Reserved: <?= (int)$promo['active_reserved_count'] ?> · Remaining: <?= (int)$promo['slots_remaining'] ?>)
                </span>
            </div>
        </div>

        <form method="post" action="/admin/course-purchases#pricing-controls" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr)); gap:10px; align-items:end; margin-bottom:16px;">
            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
            <input type="hidden" name="action" value="update_pricing">
            <div><label style="font-size:12px; font-weight:700;">Monthly Base (₹)</label><input type="number" step="0.01" name="monthly_base_inr" class="form-control" value="<?= number_format($promo['monthly_base_paise'] / 100, 2, '.', '') ?>" required></div>
            <div><label style="font-size:12px; font-weight:700;">Annual Original (₹)</label><input type="number" step="0.01" name="annual_original_inr" class="form-control" value="<?= number_format($promo['annual_original_paise'] / 100, 2, '.', '') ?>" required></div>
            <div><label style="font-size:12px; font-weight:700;">Intro Discount (₹)</label><input type="number" step="0.01" name="annual_intro_discount_inr" class="form-control" value="<?= number_format((int)$promo['config']['annual_intro_discount_paise'] / 100, 2, '.', '') ?>" required></div>
            <div><label style="font-size:12px; font-weight:700;">Regular Discount (₹)</label><input type="number" step="0.01" name="annual_regular_discount_inr" class="form-control" value="<?= number_format((int)$promo['config']['annual_regular_discount_paise'] / 100, 2, '.', '') ?>" required></div>
            <div><label style="font-size:12px; font-weight:700;">Promo Slot Limit</label><input type="number" name="promo_limit" class="form-control" value="<?= (int)$promo['promo_limit'] ?>" required></div>
            <div><label style="font-size:12px; font-weight:700;">GST (%)</label><input type="number" step="0.01" name="gst_percent" class="form-control" value="<?= number_format($promo['gst_bps'] / 100, 2, '.', '') ?>" required></div>
            <div><label style="font-size:12px; font-weight:700;">Accounts Copy Email</label><input type="email" name="accounts_email" class="form-control" value="<?= Helper::e((string)($promo['config']['accounts_email'] ?? '')) ?>" placeholder="accounts@example.com"></div>
            <div><label style="font-size:12px; font-weight:700;">Seller Legal Name</label><input type="text" name="seller_legal_name" class="form-control" value="<?= Helper::e((string)($promo['config']['seller_legal_name'] ?? '')) ?>" placeholder="Optional statutory name"></div>
            <div><label style="font-size:12px; font-weight:700;">Seller GSTIN</label><input type="text" name="seller_gstin" class="form-control" value="<?= Helper::e((string)($promo['config']['seller_gstin'] ?? '')) ?>" placeholder="Optional 15-char GSTIN"></div>
            <div>
                <label style="font-size:12px; font-weight:700;">GST Supply Mode</label>
                <?php $tsm = (string)($promo['config']['tax_supply_mode'] ?? 'unconfigured'); ?>
                <select name="tax_supply_mode" class="form-control">
                    <option value="unconfigured" <?= $tsm === 'unconfigured' ? 'selected' : '' ?>>Unconfigured (Payment Receipt Only)</option>
                    <option value="intra_state_cgst_sgst" <?= $tsm === 'intra_state_cgst_sgst' ? 'selected' : '' ?>>Intra-State (CGST + SGST)</option>
                    <option value="inter_state_igst" <?= $tsm === 'inter_state_igst' ? 'selected' : '' ?>>Inter-State (IGST)</option>
                </select>
            </div>
            <div><label style="font-size:12px; font-weight:700;">Reason / Note</label><input type="text" name="reason" class="form-control" placeholder="e.g. Official 2027 launch pricing"></div>
            <div style="display:flex; flex-direction:column; gap:6px;">
                <label style="display:flex; gap:6px; align-items:center; font-size:12px; font-weight:700;"><input type="checkbox" name="promo_enabled" value="1" <?= $promo['promo_enabled'] ? 'checked' : '' ?>> Promo Enabled</label>
                <button type="submit" class="btn btn-primary btn-sm">Update Pricing</button>
            </div>
        </form>

        <?php if (!empty($pricingAudit)): ?>
            <div style="font-size:12px; font-weight:700; margin-bottom:6px;">Recent Pricing Audit Log</div>
            <div style="overflow-x:auto;">
                <table style="width:100%; border-collapse:collapse; font-size:12px;">
                    <thead><tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);"><th style="padding:6px;">When</th><th style="padding:6px;">Admin</th><th style="padding:6px;">Reason</th></tr></thead>
                    <tbody>
                        <?php foreach ($pricingAudit as $pa): ?>
                            <tr style="border-bottom:1px solid var(--il-border,#E5E7EB);">
                                <td style="padding:6px;"><?= Helper::e((string)$pa['created_at']) ?></td>
                                <td style="padding:6px;"><?= Helper::e((string)($pa['admin_name'] ?: ('Admin #' . $pa['admin_user_id']))) ?></td>
                                <td style="padding:6px;"><?= Helper::e((string)($pa['reason'] ?: '—')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- INDIVIDUAL COURSE BANNER MANAGEMENT (ALL 13 AIQC COURSES) -->
    <div id="course-banners" class="card" style="padding:18px; margin-top:24px;">
        <h2 style="margin:0 0 4px; font-size:1.15rem;">Individual Course Banner Management (13 AIQC Courses)</h2>
        <p class="muted" style="font-size:12px; margin:0 0 14px;">Upload, preview, replace, or remove banners individually (JPG, PNG, WEBP up to 5 MB; stored privately outside web root).</p>

        <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr)); gap:14px;">
            <?php foreach ($aiqcCourses as $ac):
                $cid = (int)$ac['id'];
                $hasCustom = !empty($ac['banner_storage_path']);
            ?>
                <div style="border:1px solid var(--il-border,#E5E7EB); border-radius:10px; padding:12px; display:flex; flex-direction:column; gap:8px;">
                    <img src="<?= Helper::e(AiqcCourseManager::getCourseBannerUrl($cid)) ?>&amp;v=<?= $hasCustom ? md5((string)$ac['banner_storage_path']) : 'def' ?>" alt="<?= Helper::e((string)$ac['title']) ?>" style="width:100%; aspect-ratio:16/9; object-fit:cover; border-radius:6px; background:#0f172a;">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:6px;">
                        <strong style="font-size:13px;"><?= Helper::e((string)$ac['title']) ?></strong>
                        <span class="badge <?= $hasCustom ? 'badge-success' : 'badge-info' ?>" style="font-size:10px;"><?= $hasCustom ? 'Custom' : 'Default' ?></span>
                    </div>
                    <form method="post" action="/admin/course-purchases#course-banners" enctype="multipart/form-data" style="display:grid; gap:6px;">
                        <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                        <input type="hidden" name="action" value="upload_banner">
                        <input type="hidden" name="course_id" value="<?= $cid ?>">
                        <input type="file" name="banner_file" accept=".jpg,.jpeg,.png,.webp" required class="form-control" style="font-size:11px; padding:4px;">
                        <button type="submit" class="btn btn-sm btn-outline"><?= $hasCustom ? 'Replace Banner' : 'Upload Banner' ?></button>
                    </form>
                    <?php if ($hasCustom): ?>
                        <form method="post" action="/admin/course-purchases#course-banners">
                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="remove_banner">
                            <input type="hidden" name="course_id" value="<?= $cid ?>">
                            <button type="submit" class="btn btn-sm btn-ghost" style="width:100%; color:#991B1B;">Remove Banner</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($bannerHistory)): ?>
            <div style="font-size:12px; font-weight:700; margin:16px 0 6px;">Recent Banner Change History</div>
            <div style="overflow-x:auto;">
                <table style="width:100%; border-collapse:collapse; font-size:12px;">
                    <thead><tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);"><th style="padding:6px;">When</th><th style="padding:6px;">Course</th><th style="padding:6px;">Action</th><th style="padding:6px;">Admin</th></tr></thead>
                    <tbody>
                        <?php foreach ($bannerHistory as $bh): ?>
                            <tr style="border-bottom:1px solid var(--il-border,#E5E7EB);">
                                <td style="padding:6px;"><?= Helper::e((string)$bh['created_at']) ?></td>
                                <td style="padding:6px;"><?= Helper::e((string)($bh['course_title'] ?: ('Course #' . $bh['course_id']))) ?></td>
                                <td style="padding:6px;"><?= Helper::e(ucfirst((string)$bh['action'])) ?></td>
                                <td style="padding:6px;"><?= Helper::e((string)($bh['admin_name'] ?: ('Admin #' . $bh['admin_user_id']))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php require Helper::view('layouts/footer.php'); ?>
