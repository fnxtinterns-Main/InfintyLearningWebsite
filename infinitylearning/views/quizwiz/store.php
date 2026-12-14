<?php
use App\Auth;
use App\Helper;
use App\Aiverse;
use App\Database;
use App\Session;
use App\School;

$user = Auth::user();
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : null;
if ($user && !School::isQuizWiz($schoolId) && !Auth::isSuperAdmin()) {
    Session::flash('error', 'Course Store is only available inside the QuizWiz portal.');
    Helper::redirect('/dashboard');
}

$db = Database::connect();
$qwSchoolId = $schoolId;
if (!$qwSchoolId) {
    $qwSchoolId = (int)$db->query("SELECT id FROM schools WHERE UPPER(name) LIKE '%QUIZWIZ%' OR UPPER(code) = 'QUIZWIZ' LIMIT 1")->fetchColumn();
}

$courses = Aiverse::getCourses('published', $qwSchoolId ?: 0, false, false);
$todayDate = date('Y-m-d');
$courses = array_values(array_filter($courses, static function ($c) use ($todayDate) {
    return empty($c['active_until']) || $c['active_until'] >= $todayDate;
}));
$enrolledIds = [];
if ($user) {
    try {
        $st = $db->prepare("SELECT course_id FROM aiverse_enrollments WHERE student_user_id = ?");
        $st->execute([(int)$user['id']]);
        $enrolledIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (\Throwable $e) {}
}

$pageTitle = 'QuizWiz Store — Infinity Learning';
$focusCourseId = (int)($_GET['course'] ?? 0);
if ($focusCourseId > 0) {
    foreach ($courses as $fc) {
        if ((int)$fc['id'] === $focusCourseId) {
            $pageTitle = $fc['title'] . ' — QuizWiz Competition';
            $ogTitle = '🏆 Join QUIZWIZ: ' . $fc['title'];
            $prizeLine = !empty($fc['prize_info']) ? ' Prizes: ' . $fc['prize_info'] . '.' : '';
            $ogDescription = 'To play & compete in the QUIZWIZ competition, register and enroll now!' . $prizeLine . ' ' . ($fc['tagline'] ?: '');
            $ogUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'infintylearning.net') . '/quizwiz/courses?course=' . $focusCourseId;
            if (!empty($fc['thumbnail_url'])) {
                $ogImage = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'infintylearning.net') . $fc['thumbnail_url'];
            }
            break;
        }
    }
}
require VIEW_PATH . '/layouts/header.php';
?>
<section class="section-sm" style="background:linear-gradient(135deg,#0F172A 0%,#1E293B 100%); color:#fff; padding:34px 0;">
    <div class="container">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
            <div>
                <span class="badge" style="background:#FF7A18; color:#fff; font-weight:700; margin-bottom:8px;">QUIZWIZ STORE</span>
                <h1 style="margin:0; font-size:28px; color:#fff;">Courses &amp; Test Series</h1>
                <p style="margin:6px 0 0; color:#CBD5E1; font-size:14px;">Enroll with Razorpay to unlock timed tests, folders, and instant results.</p>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="/quizwiz/daily-quiz" class="btn btn-sm" style="background:rgba(255,255,255,0.12); color:#fff; border:1px solid rgba(255,255,255,0.35); font-weight:700;">⚡ Today's Daily Quiz</a>
                <a href="/quizwiz/puzzles" class="btn btn-sm" style="background:rgba(255,255,255,0.12); color:#fff; border:1px solid rgba(255,255,255,0.35); font-weight:700;">🧩 Brain Puzzles</a>
            </div>
        </div>
    </div>
</section>

<section class="section-sm">
    <div class="container">
        <div style="display:flex; gap:12px; margin-bottom:22px; flex-wrap:wrap; align-items:center; justify-content:space-between;">
            <input type="text" id="courseSearch" class="form-control" placeholder="Search QuizWiz courses..." style="max-width:360px;" oninput="filterCourses()">
            <div class="muted" style="font-size:13.5px;">Showing <strong><?= count($courses) ?></strong> active courses</div>
        </div>

        <?php if (empty($courses)): ?>
            <div class="card" style="padding:38px; text-align:center;">
                <h3 style="margin:0 0 8px;">No QuizWiz courses published yet</h3>
                <p class="muted" style="margin:0;">Admins can add courses from <code>/school/courses</code>.</p>
            </div>
        <?php else: ?>
            <div id="courseGrid" style="display:grid; grid-template-columns:repeat(auto-fill, minmax(285px, 1fr)); gap:18px;">
                <?php foreach ($courses as $c): ?>
                    <?php
                        $cid = (int)$c['id'];
                        $baseFee = (float)($c['fee'] ?? 0);
                        $price = Aiverse::effectiveFee($c);
                        $isEnrolled = in_array($cid, $enrolledIds, true);
                        $thumb = $c['thumbnail_url'] ?? '';
                        $isHighlighted = ((int)($_GET['course'] ?? 0) === $cid);
                    ?>
                    <div id="course-card-<?= $cid ?>" class="card course-card" data-title="<?= Helper::e(strtolower($c['title'] ?? '')) ?>" style="display:flex; flex-direction:column; overflow:hidden; padding:0;<?= $isHighlighted ? ' border:2px solid #FF7A18; box-shadow:0 8px 24px rgba(255,122,24,0.18);' : '' ?>">
                        <?php if ($thumb): ?>
                            <img src="<?= Helper::e($thumb) ?>" alt="<?= Helper::e($c['title']) ?>" style="width:100%; height:145px; object-fit:cover;">
                        <?php else: ?>
                            <div style="height:86px; background:linear-gradient(135deg,#FF7A18,#F59E0B); display:flex; align-items:center; justify-content:space-between; padding:0 18px; color:#fff;">
                                <span style="font-weight:800; font-size:13px; text-transform:uppercase; letter-spacing:0.04em;"><?= Helper::e($c['category'] ?? 'QuizWiz') ?></span>
                                <span style="font-size:26px;">🎯</span>
                            </div>
                        <?php endif; ?>
                        <div style="padding:16px; flex:1; display:flex; flex-direction:column;">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px; gap:6px;">
                                <span class="badge badge-primary"><?= Helper::e($c['duration'] ?? 'Test Series') ?></span>
                                <?php if ($isEnrolled): ?>
                                    <span class="badge badge-success">Enrolled ✓</span>
                                <?php elseif (!empty($c['is_starred'])): ?>
                                    <span class="badge" style="background:#FEF3C7; color:#92400E;">⭐ Featured</span>
                                <?php endif; ?>
                            </div>
                            <h3 style="margin:0 0 6px; font-size:17px;"><?= Helper::e($c['title']) ?></h3>
                            <?php if (!empty($c['prize_info'])): ?>
                                <div style="margin-bottom:6px;"><span class="badge" style="background:#ECFDF5; color:#065F46; font-weight:700;">🏆 <?= Helper::e($c['prize_info']) ?></span></div>
                            <?php endif; ?>
                            <p class="muted" style="font-size:13px; margin:0 0 14px; flex:1;"><?= Helper::e(mb_strimwidth((string)($c['tagline'] ?: $c['overview'] ?? ''), 0, 105, '...')) ?></p>
                            <div style="display:flex; align-items:center; justify-content:space-between; border-top:1px solid var(--il-border); padding-top:12px;">
                                <div>
                                    <?php if ($price > 0): ?>
                                        <span style="font-size:19px; font-weight:800; color:var(--il-text);">₹<?= number_format($price, 2) ?></span>
                                        <?php if (!empty($c['apply_gst'])): ?>
                                            <div class="muted" style="font-size:10.5px;">₹<?= number_format($baseFee, 0) ?> + 18% GST</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="font-size:17px; font-weight:800; color:#16A34A;">FREE</span>
                                    <?php endif; ?>
                                </div>
                                <div style="display:flex; align-items:center; gap:6px;">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="openShareModal(<?= $cid ?>, <?= htmlspecialchars(json_encode($c['title']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($c['prize_info'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)" title="Share course">📤 Share</button>
                                    <?php if (!$user): ?>
                                        <a href="/register?type=student" class="btn btn-sm btn-primary">Register &amp; Compete →</a>
                                    <?php elseif ($isEnrolled): ?>
                                        <a href="/dashboard" class="btn btn-sm btn-outline-primary">Open Tests →</a>
                                    <?php elseif ($price <= 0): ?>
                                        <form method="post" action="/aiverse/enroll" style="margin:0;">
                                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                            <input type="hidden" name="course_id" value="<?= $cid ?>">
                                            <button type="submit" class="btn btn-sm btn-success">Enroll Free</button>
                                        </form>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-sm btn-primary" onclick="buyCourse(<?= $cid ?>, this)">Buy Now</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<div id="qwShareModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.6); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div style="background:#fff; border-radius:14px; max-width:460px; width:100%; padding:22px; box-shadow:0 20px 50px rgba(0,0,0,0.25);">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
            <h3 style="margin:0; font-size:17px;">🏆 Share QuizWiz Competition</h3>
            <button type="button" class="btn btn-xs btn-outline-secondary" onclick="document.getElementById('qwShareModal').style.display='none'">✕</button>
        </div>
        <textarea id="qwShareMsg" rows="4" readonly style="width:100%; padding:10px; border:1px solid var(--il-border); border-radius:8px; font-size:13px; margin-bottom:12px; background:#F8FAFC;"></textarea>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
            <a id="qwShareWa" target="_blank" rel="noopener" class="btn btn-sm" style="background:#25D366; color:#fff; text-align:center; font-weight:700;">💬 WhatsApp</a>
            <a id="qwShareFb" target="_blank" rel="noopener" class="btn btn-sm" style="background:#1877F2; color:#fff; text-align:center; font-weight:700;">📘 Facebook</a>
            <button type="button" onclick="copyQwShare(this)" class="btn btn-sm" style="background:linear-gradient(135deg,#E1306C,#F77737); color:#fff; font-weight:700;">📸 Copy for Instagram</button>
            <a id="qwShareMail" class="btn btn-sm btn-outline-primary" style="text-align:center; font-weight:700;">✉️ Email</a>
        </div>
    </div>
</div>

<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
function openShareModal(courseId, title, prize) {
    const url = window.location.origin + '/quizwiz/courses?course=' + courseId;
    const prizeText = prize ? ` Prizes: ${prize}!` : '';
    const msg = `🏆 To play & compete in the QUIZWIZ competition ("${title}"), register and enroll now! Beat the timer, climb the leaderboard, and win exciting prizes!${prizeText}\n👉 ${url}`;
    document.getElementById('qwShareMsg').value = msg;
    document.getElementById('qwShareWa').href = 'https://wa.me/?text=' + encodeURIComponent(msg);
    document.getElementById('qwShareFb').href = 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(url) + '&quote=' + encodeURIComponent(msg);
    document.getElementById('qwShareMail').href = 'mailto:?subject=' + encodeURIComponent('Join QUIZWIZ Competition: ' + title + ' & Win Prizes!') + '&body=' + encodeURIComponent(msg);
    document.getElementById('qwShareModal').style.display = 'flex';
}
function copyQwShare(btn) {
    const txt = document.getElementById('qwShareMsg').value;
    navigator.clipboard.writeText(txt).then(() => {
        const old = btn.innerText;
        btn.innerText = '✅ Copied! Paste anywhere';
        setTimeout(() => btn.innerText = old, 2200);
    });
}
<?php if (!empty($_GET['course'])): ?>
document.addEventListener('DOMContentLoaded', () => {
    const el = document.getElementById('course-card-<?= (int)$_GET['course'] ?>');
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
});
<?php endif; ?>
function filterCourses() {
    const q = (document.getElementById('courseSearch').value || '').toLowerCase().trim();
    document.querySelectorAll('.course-card').forEach(card => {
        card.style.display = card.dataset.title.includes(q) ? 'flex' : 'none';
    });
}
async function buyCourse(courseId, btn) {
    const orig = btn.innerText;
    btn.disabled = true;
    btn.innerText = 'Starting...';
    try {
        const res = await fetch('/payment/create-order', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ course_id: courseId })
        });
        const order = await res.json();
        if (!order.success) {
            alert(order.error || 'Could not start payment.');
            btn.disabled = false;
            btn.innerText = orig;
            return;
        }
        const rzp = new Razorpay({
            key: order.key_id,
            amount: order.amount,
            currency: order.currency,
            name: order.company_name,
            description: order.description,
            order_id: order.order_id,
            prefill: order.prefill,
            theme: { color: order.theme_color || '#FF7A18' },
            handler: async function (response) {
                const vRes = await fetch('/payment/verify', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        razorpay_order_id: response.razorpay_order_id,
                        razorpay_payment_id: response.razorpay_payment_id,
                        razorpay_signature: response.razorpay_signature,
                        course_id: courseId,
                        amount: order.amount_inr
                    })
                });
                const vData = await vRes.json();
                if (vData.success) {
                    window.location.href = '/dashboard';
                } else {
                    alert(vData.error || 'Verification failed');
                }
            },
            modal: {
                ondismiss: function () { btn.disabled = false; btn.innerText = orig; }
            }
        });
        rzp.open();
    } catch (e) {
        alert('Network error starting checkout.');
        btn.disabled = false;
        btn.innerText = orig;
    }
}
</script>
<?php require VIEW_PATH . '/layouts/footer.php'; ?>
