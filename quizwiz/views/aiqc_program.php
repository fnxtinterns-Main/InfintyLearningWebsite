<?php
declare(strict_types=1);

use App\AiqcCourseManager;
use App\Auth;
use App\Database;
use App\Helper;
use App\Session;

$db       = Database::connect();
$hier     = AiqcCourseManager::ensureHierarchy($db);
$parent   = $hier['parent'];
$children = $hier['children'];
$promo    = AiqcCourseManager::getPromoStatus($db);

$annualOrigInr  = $promo['annual_original_paise'] / 100;
$annualDiscInr  = $promo['active_annual_discount_paise'] / 100;
$annualBaseInr  = $promo['active_annual_base_paise'] / 100;
$annualTaxInr   = $promo['active_annual_tax_paise'] / 100;
$annualFinalInr = $promo['active_annual_final_paise'] / 100;

$monthlyBaseInr  = $promo['monthly_base_paise'] / 100;
$monthlyTaxInr   = $promo['monthly_tax_paise'] / 100;
$monthlyFinalInr = $promo['monthly_final_paise'] / 100;

$loggedIn = Auth::check();
$user     = $loggedIn ? Auth::user() : null;
$userId   = $user ? (int)$user['id'] : 0;
$overview = $userId > 0 ? AiqcCourseManager::getStudentAiqcOverview($db, $userId) : null;

$hasAnnual      = $overview ? (bool)$overview['has_annual'] : false;
$ownedMonthlyId = $overview ? $overview['owned_monthly_id'] : null;

$pageTitle = 'All India Quiz Championship 2027 — QuizWiz';
require Helper::view('layouts/header.php');
?>
<section style="background:radial-gradient(circle at top,#1c1917 0%,#09090b 100%); color:#fef3c7; padding:36px 16px; border-bottom:2px solid #d97706;">
    <div style="max-width:1100px; margin:0 auto; text-align:center;">
        <div style="margin:0 auto 18px; max-width:900px; border-radius:14px; overflow:hidden; border:1px solid rgba(217,119,6,0.45); background:#0f172a;">
            <img src="<?= Helper::e(AiqcCourseManager::getCourseBannerUrl((int)$parent['id'])) ?>" alt="<?= Helper::e((string)$parent['title']) ?>" style="width:100%; max-height:260px; object-fit:cover; display:block;">
        </div>
        <div style="font-size:12px; font-weight:800; letter-spacing:2px; color:#f59e0b; text-transform:uppercase;">FutureNxt · QuizWiz Official Championship</div>
        <h1 style="margin:8px 0 6px; font-size:clamp(1.8rem,4vw,2.75rem); color:#fde68a; font-weight:900;">ALL INDIA QUIZ CHAMPIONSHIP 2027</h1>
        <p style="margin:0 auto 14px; max-width:680px; color:#e5e7eb; font-size:15px;">Compete. Learn. Win! 1 January 2027 – 31 December 2027 · 12 Monthly Challenger Courses</p>
        <div style="display:flex; gap:8px; justify-content:center; flex-wrap:wrap; margin-bottom:16px;">
            <?php foreach (['Current Affairs', 'General Science', 'Freedom Fighters', 'History', 'Geography'] as $pill): ?>
                <span style="padding:5px 14px; border-radius:999px; border:1px solid #d97706; background:rgba(217,119,6,0.12); color:#fde68a; font-size:12px; font-weight:700;"><?= Helper::e($pill) ?></span>
            <?php endforeach; ?>
        </div>
        <?php if ($promo['is_intro_active']): ?>
            <div style="display:inline-block; padding:6px 14px; border-radius:999px; background:rgba(16,185,129,0.18); border:1px solid #10b981; color:#a7f3d0; font-size:12px; font-weight:700; margin-bottom:16px;">
                First 1,000 Buyers Offer Active · <?= number_format((int)$promo['slots_remaining']) ?> of <?= number_format((int)$promo['promo_limit']) ?> slots remaining
            </div>
        <?php else: ?>
            <div style="display:inline-block; padding:6px 14px; border-radius:999px; background:rgba(245,158,11,0.16); border:1px solid #f59e0b; color:#fde68a; font-size:12px; font-weight:700; margin-bottom:16px;">
                Standard Annual Pricing · Save ₹<?= number_format($annualDiscInr, 0) ?> off ₹<?= number_format($annualOrigInr, 0) ?>
            </div>
        <?php endif; ?>
        <div style="display:flex; gap:12px; justify-content:center; flex-wrap:wrap;">
            <?php if ($hasAnnual): ?>
                <span class="btn btn-primary" style="background:#059669; border-color:#059669;">✓ Annual AIQC 2027 Package Active (All 12 Challengers Unlocked)</span>
            <?php elseif ($loggedIn): ?>
                <button type="button" class="btn btn-primary" style="background:#d97706; border-color:#d97706; color:#09090b; font-weight:800; white-space:normal; height:auto; line-height:1.35; text-align:center; max-width:100%;" onclick="buyAiqcCourse(<?= (int)$parent['id'] ?>, <?= Helper::e(json_encode((string)$parent['title'])) ?>, <?= $annualFinalInr ?>)">
                    Option B: Buy Complete Annual Package — <span style="text-decoration:line-through; opacity:0.75;">₹<?= number_format($annualOrigInr, 0) ?></span> ₹<?= number_format($annualBaseInr, 0) ?> + 18% GST (₹<?= number_format($annualFinalInr, 2) ?>)
                </button>
            <?php else: ?>
                <a href="/login" class="btn btn-primary" style="background:#d97706; border-color:#d97706; color:#09090b; font-weight:800; white-space:normal; height:auto; line-height:1.35; text-align:center;">
                    Log in to Enroll — ₹<?= number_format($annualBaseInr, 0) ?> + 18% GST (₹<?= number_format($annualFinalInr, 2) ?>)
                </a>
            <?php endif; ?>
            <a href="/all-india-quiz-championship-2027/verify-purchase" class="btn btn-outline" style="color:#fde68a; border-color:#d97706;">Purchased on QUIZWIZ Application? Verify Here →</a>
        </div>
    </div>
</section>

<div style="max-width:1100px; margin:0 auto; padding:28px 16px 56px;">
    <!-- Purchase Options Comparison -->
    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr)); gap:16px; margin-bottom:26px;">
        <div class="card" style="padding:20px; border-top:4px solid #4F46E5;">
            <div style="font-size:11px; font-weight:800; color:#4F46E5; text-transform:uppercase;">Option A · Single Month</div>
            <h2 style="margin:4px 0 8px; font-size:1.15rem;">Individual Monthly Challenger</h2>
            <div style="font-size:14px; font-weight:800; color:#1E293B; margin-bottom:6px;">
                ₹<?= number_format($monthlyBaseInr, 0) ?> <span class="muted" style="font-weight:500;">+ ₹<?= number_format($monthlyTaxInr, 2) ?> (18% GST) =</span> ₹<?= number_format($monthlyFinalInr, 2) ?>
            </div>
            <p class="muted" style="font-size:13px; margin:0;">Purchase access to <strong>one</strong> monthly Challenger course of your choice. Multiple separate monthly purchases are not permitted.</p>
        </div>
        <div class="card" style="padding:20px; border-top:4px solid #D97706;">
            <div style="font-size:11px; font-weight:800; color:#D97706; text-transform:uppercase;">Option B · Complete 1-Year Access</div>
            <h2 style="margin:4px 0 8px; font-size:1.15rem;">Annual AIQC 2027 Package</h2>
            <div style="font-size:14px; font-weight:800; color:#1E293B; margin-bottom:6px;">
                <span style="text-decoration:line-through; color:#94A3B8; font-weight:500;">₹<?= number_format($annualOrigInr, 0) ?></span>
                ₹<?= number_format($annualBaseInr, 0) ?>
                <span class="muted" style="font-weight:500;">(Save ₹<?= number_format($annualDiscInr, 0) ?>) + ₹<?= number_format($annualTaxInr, 2) ?> (18% GST) =</span>
                ₹<?= number_format($annualFinalInr, 2) ?>
            </div>
            <p class="muted" style="font-size:13px; margin:0;">One annual enrollment unlocks <strong>all 12 Monthly Challenger courses</strong> (Jan–Dec 2027) and grants official 2027 championship participation eligibility.</p>
        </div>
    </div>

    <h2 style="margin:0 0 12px; font-size:1.25rem;">12 Monthly Challenger Courses (2027)</h2>
    <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,250px),1fr)); gap:14px;">
        <?php foreach ($children as $ch):
            $cid = (int)$ch['id'];
            $isOwned = $hasAnnual || ($ownedMonthlyId === $cid) || ($overview && in_array($cid, $overview['enrolled_ids'], true));
            $blockedByOtherMonth = !$hasAnnual && $ownedMonthlyId !== null && $ownedMonthlyId !== $cid;
        ?>
            <div class="card" style="padding:14px; display:flex; flex-direction:column; justify-content:space-between; gap:10px;">
                <div>
                    <img src="<?= Helper::e(AiqcCourseManager::getCourseBannerUrl($cid)) ?>" alt="<?= Helper::e((string)$ch['title']) ?>" style="width:100%; aspect-ratio:16/9; object-fit:cover; border-radius:8px; margin-bottom:10px; display:block; background:#0f172a;">
                    <div style="font-size:11px; font-weight:800; color:#D97706;">MONTH <?= (int)$ch['aiqc_month_number'] ?> OF 12</div>
                    <h3 style="margin:4px 0; font-size:15px;"><?= Helper::e((string)$ch['title']) ?></h3>
                    <div class="muted" style="font-size:12px;"><?= Helper::e((string)$ch['active_from']) ?> to <?= Helper::e((string)$ch['active_until']) ?></div>
                    <div style="font-size:12px; font-weight:700; margin-top:4px;">₹<?= number_format($monthlyBaseInr, 0) ?> + 18% GST = ₹<?= number_format($monthlyFinalInr, 2) ?></div>
                </div>
                <div>
                    <?php if ($isOwned): ?>
                        <span class="badge badge-success" style="display:inline-block;">✓ <?= $hasAnnual ? 'Included in Annual Package' : 'Enrolled' ?></span>
                    <?php elseif ($blockedByOtherMonth): ?>
                        <span class="muted" style="font-size:12px;">Unavailable (1 monthly Challenger limit reached; upgrade to Annual Package above)</span>
                    <?php elseif ($loggedIn): ?>
                        <button type="button" class="btn btn-sm btn-outline" style="width:100%;" onclick="buyAiqcCourse(<?= $cid ?>, <?= Helper::e(json_encode((string)$ch['title'])) ?>, <?= $monthlyFinalInr ?>)">
                            Buy Monthly (₹<?= number_format($monthlyFinalInr, 2) ?>)
                        </button>
                    <?php else: ?>
                        <a href="/login" class="btn btn-sm btn-outline" style="width:100%;">Log in to Buy (₹<?= number_format($monthlyFinalInr, 2) ?>)</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php if ($loggedIn): ?>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
const aiqcCsrf = <?= json_encode(Session::csrfToken()) ?>;
function buyAiqcCourse(courseId, title, fee) {
    fetch('/payment/create-order', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({ csrf: aiqcCsrf, course_id: courseId })
    })
    .then(r => r.json())
    .then(d => {
        if (!d || !d.success) {
            alert((d && d.error) ? d.error : 'Unable to initiate payment.');
            return;
        }
        if (typeof Razorpay === 'undefined') {
            alert('Razorpay checkout failed to load.');
            return;
        }
        const rzp = new Razorpay({
            key: d.key_id,
            amount: d.amount,
            currency: d.currency || 'INR',
            name: 'Infinity Learning / QuizWiz',
            description: title,
            order_id: d.order_id,
            handler: function (res) {
                fetch('/payment/verify', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({
                        csrf: aiqcCsrf,
                        course_id: courseId,
                        amount: d.amount / 100,
                        razorpay_order_id: res.razorpay_order_id,
                        razorpay_payment_id: res.razorpay_payment_id,
                        razorpay_signature: res.razorpay_signature
                    })
                })
                .then(r => r.json())
                .then(v => {
                    if (v && v.success) {
                        window.location.href = v.redirect_url || '/dashboard';
                    } else {
                        alert((v && v.error) ? v.error : 'Payment verification failed.');
                    }
                });
            }
        });
        rzp.open();
    })
    .catch(() => alert('Network error initiating checkout.'));
}
</script>
<?php endif; ?>
<?php require Helper::view('layouts/footer.php'); ?>
