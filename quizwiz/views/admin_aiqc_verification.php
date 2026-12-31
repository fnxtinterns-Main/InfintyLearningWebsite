<?php
declare(strict_types=1);

use App\AiqcVerification;
use App\Auth;
use App\Database;
use App\Helper;
use App\Session;

Auth::requireRole('admin');
$user    = Auth::user();
$adminId = (int)$user['id'];
$db      = Database::connect();
AiqcVerification::ensureTables($db);

$flashOk  = Session::flash('success');
$flashErr = Session::flash('error');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'aiqc_review_action') {
    if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        http_response_code(403);
        $flashErr = 'Invalid security token.';
    } else {
        try {
            $verId  = (int)($_POST['verification_id'] ?? 0);
            $op     = trim((string)($_POST['review_op'] ?? ''));
            AiqcVerification::reviewAction($db, $verId, $adminId, $op, [
                'reason'              => (string)($_POST['reason'] ?? ''),
                'verification_source' => (string)($_POST['verification_source'] ?? ''),
                'confirm_verified'    => !empty($_POST['confirm_verified']),
                'ip_address'          => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            ]);
            Session::flash('success', "Verification #{$verId}: action '{$op}' completed.");
            Helper::redirect('/admin/aiqc-verification?id=' . $verId . '&status=' . urlencode((string)($_GET['status'] ?? '')));
        } catch (\Throwable $e) {
            $flashErr = $e->getMessage();
        }
    }
}

$statusFilter = trim((string)($_GET['status'] ?? ''));
$search       = trim((string)($_GET['q'] ?? ''));
$rows         = AiqcVerification::listVerifications($db, $statusFilter !== '' ? $statusFilter : null, $search !== '' ? $search : null);
$selectedId   = (int)($_GET['id'] ?? ($rows[0]['id'] ?? 0));
$detail       = $selectedId > 0 ? AiqcVerification::getVerificationDetail($db, $selectedId) : null;

$pageTitle = 'Admin AIQC 2027 Verification — QuizWiz';
require Helper::view('layouts/header.php');
?>
<div style="max-width:1200px; margin:0 auto; padding:24px 16px 48px;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px;">
        <div>
            <div style="font-size:11px; font-weight:800; color:#EA580C; text-transform:uppercase;">🛡️ Administrator Verification Console</div>
            <h1 style="margin:4px 0 0; font-size:1.5rem;">AIQC 2027 Manual Purchase Verification</h1>
            <p class="muted" style="margin:4px 0 0; font-size:0.9rem;">Independently verify AIQC purchase records before approving official 2027 championship eligibility.</p>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="/admin" class="btn btn-sm btn-ghost">← Admin Dashboard</a>
            <a href="/admin/weekly-quizzes" class="btn btn-sm btn-outline">📋 Weekly Quizzes &amp; Pool</a>
        </div>
    </div>

    <?php if ($flashOk): ?><div class="card" style="padding:12px 16px; margin-bottom:14px; background:#ECFDF5; color:#065F46;"><?= Helper::e($flashOk) ?></div><?php endif; ?>
    <?php if ($flashErr): ?><div class="card" style="padding:12px 16px; margin-bottom:14px; background:#FEF2F2; color:#991B1B;"><?= Helper::e($flashErr) ?></div><?php endif; ?>

    <!-- Filter & Search Bar -->
    <form method="get" action="/admin/aiqc-verification" class="card" style="padding:14px 16px; margin-bottom:18px; display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
        <select name="status" class="form-control" style="max-width:230px;">
            <option value="">All Statuses</option>
            <?php foreach (['pending_review', 'under_review', 'additional_info_required', 'approved', 'rejected', 'suspended'] as $st): ?>
                <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= Helper::e(AiqcVerification::statusMeta($st)['label']) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="q" value="<?= Helper::e($search) ?>" placeholder="Search name, email, AIQC ID, order ref..." class="form-control" style="flex:1; min-width:220px;">
        <button type="submit" class="btn btn-primary btn-sm">Filter</button>
        <?php if ($statusFilter !== '' || $search !== ''): ?>
            <a href="/admin/aiqc-verification" class="btn btn-sm btn-ghost">Reset</a>
        <?php endif; ?>
    </form>

    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(360px,1fr)); gap:18px; align-items:start;">
        <!-- Requests List -->
        <div class="card" style="padding:16px; overflow-x:auto;">
            <h2 style="margin:0 0 12px; font-size:1.05rem;">Verification Queue (<?= count($rows) ?>)</h2>
            <?php if (empty($rows)): ?>
                <p class="muted" style="font-size:13px;">No verification requests match your filter.</p>
            <?php else: ?>
                <table style="width:100%; border-collapse:collapse; font-size:13px;">
                    <thead>
                        <tr style="text-align:left; border-bottom:1px solid var(--il-border,#E5E7EB);">
                            <th style="padding:6px;">Student / Account</th>
                            <th style="padding:6px;">AIQC ID / Order</th>
                            <th style="padding:6px;">Status</th>
                            <th style="padding:6px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $r): $sm = AiqcVerification::statusMeta((string)$r['status']); ?>
                            <tr style="border-bottom:1px solid var(--il-border,#E5E7EB); <?= (int)$r['id'] === $selectedId ? 'background:rgba(79,70,229,0.06);' : '' ?>">
                                <td style="padding:8px 6px;">
                                    <strong><?= Helper::e((string)$r['full_name']) ?></strong><br>
                                    <span class="muted" style="font-size:11px;"><?= Helper::e((string)$r['quizwiz_email']) ?></span>
                                </td>
                                <td style="padding:8px 6px;">
                                    <code><?= Helper::e((string)$r['aiqc_registration_id']) ?></code><br>
                                    <span class="muted" style="font-size:11px;"><?= Helper::e((string)$r['order_reference']) ?></span>
                                </td>
                                <td style="padding:8px 6px;">
                                    <span style="padding:3px 8px; border-radius:999px; font-size:11px; font-weight:700; background:<?= Helper::e($sm['bg']) ?>; color:<?= Helper::e($sm['text']) ?>;">
                                        <?= Helper::e($sm['label']) ?>
                                    </span>
                                </td>
                                <td style="padding:8px 6px;">
                                    <a href="/admin/aiqc-verification?id=<?= (int)$r['id'] ?>&status=<?= urlencode($statusFilter) ?>&q=<?= urlencode($search) ?>" class="btn btn-sm btn-ghost">Inspect →</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Detail & Manual Approval Panel -->
        <div class="card" style="padding:18px;">
            <?php if (!$detail): ?>
                <p class="muted" style="font-size:13px;">Select a verification request to inspect evidence and take action.</p>
            <?php else:
                $v = $detail['verification'];
                $sm = AiqcVerification::statusMeta((string)$v['status']);
                $ent = $detail['entitlement'];
            ?>
                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; flex-wrap:wrap; margin-bottom:12px;">
                    <div>
                        <h2 style="margin:0; font-size:1.1rem;">Request #<?= (int)$v['id'] ?> — <?= Helper::e((string)$v['full_name']) ?></h2>
                        <div class="muted" style="font-size:12px;">QuizWiz: <?= Helper::e((string)$v['quizwiz_name']) ?> (<?= Helper::e((string)$v['quizwiz_email']) ?>)</div>
                    </div>
                    <span style="padding:4px 10px; border-radius:999px; font-size:12px; font-weight:700; background:<?= Helper::e($sm['bg']) ?>; color:<?= Helper::e($sm['text']) ?>;">
                        <?= Helper::e($sm['label']) ?>
                    </span>
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px; font-size:13px; margin-bottom:14px; padding:12px; background:var(--surface-2,#F9FAFB); border-radius:10px;">
                    <div><strong>AIQC Reg ID:</strong> <code><?= Helper::e((string)$v['aiqc_registration_id']) ?></code></div>
                    <div><strong>Order Ref:</strong> <code><?= Helper::e((string)$v['order_reference']) ?></code></div>
                    <div><strong>Purchase Date:</strong> <?= Helper::e((string)$v['purchase_date']) ?></div>
                    <div><strong>AIQC Email/Mobile:</strong> <?= Helper::e((string)($v['aiqc_email'] ?: '—')) ?> / <?= Helper::e((string)($v['aiqc_mobile'] ?: '—')) ?></div>
                    <div style="grid-column:1/-1;"><strong>Remarks:</strong> <?= Helper::e((string)($v['remarks'] ?: 'None')) ?></div>
                    <div style="grid-column:1/-1;"><strong>Entitlement:</strong> <?= $ent ? Helper::e(strtoupper((string)$ent['status']) . ' (Activated ' . $ent['activated_at'] . ')') : 'Not Issued' ?></div>
                </div>

                <div style="margin-bottom:14px;">
                    <strong style="font-size:13px;">Uploaded Documents (<?= count($detail['documents']) ?>):</strong>
                    <?php foreach ($detail['documents'] as $d): ?>
                        <div style="margin-top:4px; font-size:13px;">
                            <a href="/all-india-quiz-championship-2027/document?id=<?= (int)$d['id'] ?>" target="_blank" rel="noopener">📄 <?= Helper::e((string)$d['original_name']) ?></a>
                            <span class="muted">(<?= Helper::e((string)$d['mime_type']) ?> · <?= (int)round(((int)$d['file_size'])/1024) ?> KB)</span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Review Action Forms -->
                <div style="border-top:1px solid var(--il-border,#E5E7EB); padding-top:14px;">
                    <h3 style="margin:0 0 10px; font-size:0.95rem;">Manual Administrator Decision</h3>

                    <?php if (in_array($v['status'], ['pending_review', 'under_review', 'additional_info_required', 'rejected'], true)): ?>
                        <form method="post" action="/admin/aiqc-verification?id=<?= (int)$v['id'] ?>" style="margin-bottom:12px; padding:12px; border:1px solid #A7F3D0; background:#ECFDF5; border-radius:10px;">
                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                            <input type="hidden" name="action" value="aiqc_review_action">
                            <input type="hidden" name="verification_id" value="<?= (int)$v['id'] ?>">
                            <input type="hidden" name="review_op" value="approve">
                            <div style="font-weight:700; font-size:13px; color:#065F46; margin-bottom:8px;">Approve &amp; Activate AIQC 2027 Entitlement</div>
                            <input type="text" name="verification_source" required class="form-control" style="margin-bottom:8px;" placeholder="AIQC Ledger / Gateway Reference (required, e.g. AIQC CSV Row #412 / Razorpay)">
                            <label style="display:flex; gap:8px; align-items:flex-start; font-size:12px; margin-bottom:10px; color:#065F46;">
                                <input type="checkbox" name="confirm_verified" value="1" required>
                                <span>I confirm I have independently verified this purchase against authorized AIQC records (not solely from the uploaded screenshot).</span>
                            </label>
                            <button type="submit" class="btn btn-primary btn-sm" style="background:#059669; border-color:#059669;">✓ Approve &amp; Grant Official Eligibility</button>
                        </form>
                    <?php endif; ?>

                    <form method="post" action="/admin/aiqc-verification?id=<?= (int)$v['id'] ?>" style="display:grid; gap:8px;">
                        <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                        <input type="hidden" name="action" value="aiqc_review_action">
                        <input type="hidden" name="verification_id" value="<?= (int)$v['id'] ?>">
                        <input type="text" name="reason" class="form-control" placeholder="Reason / message (required for Request Info, Reject, or Suspend)">
                        <div style="display:flex; gap:8px; flex-wrap:wrap;">
                            <button type="submit" name="review_op" value="mark_under_review" class="btn btn-sm btn-outline">Mark Under Review</button>
                            <button type="submit" name="review_op" value="request_info" class="btn btn-sm btn-outline">Request Additional Info</button>
                            <button type="submit" name="review_op" value="reject" class="btn btn-sm btn-outline" style="color:#991B1B; border-color:#FCA5A5;">Reject</button>
                            <?php if ($v['status'] === 'approved'): ?>
                                <button type="submit" name="review_op" value="suspend" class="btn btn-sm btn-outline" style="color:#9D174D; border-color:#F9A8D4;">Suspend</button>
                            <?php elseif ($v['status'] === 'suspended'): ?>
                                <button type="submit" name="review_op" value="reinstate" class="btn btn-sm btn-outline" style="color:#065F46; border-color:#6EE7B7;">Reinstate</button>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>

                <!-- Audit & Status History -->
                <div style="margin-top:16px; border-top:1px solid var(--il-border,#E5E7EB); padding-top:12px;">
                    <strong style="font-size:13px;">Audit History:</strong>
                    <ul style="margin:6px 0 0; padding-left:18px; font-size:12px;">
                        <?php foreach ($detail['history'] as $h): ?>
                            <li style="margin-bottom:4px;">
                                <strong><?= Helper::e((string)$h['to_status']) ?></strong>
                                by <?= Helper::e((string)($h['actor_email'] ?? $h['actor_role'])) ?>
                                (<?= Helper::e((string)$h['created_at']) ?>)
                                <?php if (!empty($h['notes'])): ?>— <?= Helper::e((string)$h['notes']) ?><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php require Helper::view('layouts/footer.php'); ?>
