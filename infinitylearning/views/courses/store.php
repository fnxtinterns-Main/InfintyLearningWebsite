<?php
use App\Auth;
use App\Helper;
use App\Aiverse;
use App\Database;
use App\Session;
use App\School;

Auth::requireLogin();
$user = Auth::user();
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : null;
if (!School::isQuizWiz($schoolId) && !Auth::isSuperAdmin()) {
    Session::flash('error', 'Course Store is only available inside the QuizWiz portal.');
    Helper::redirect('/dashboard');
}

$courses = Aiverse::getCourses('published');
$enrolledIds = [];

try {
    $db = Database::connect();
    $st = $db->prepare("SELECT course_id FROM aiverse_enrollments WHERE student_user_id = ?");
    $st->execute([(int)$user['id']]);
    $enrolledIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
} catch (\Throwable $e) {}

$pageTitle = 'Course Store — Infinity Learning';
require VIEW_PATH . '/layouts/header.php';
?>
<section class="section-sm" style="background:linear-gradient(135deg,#0F172A 0%,#1E293B 100%); color:#fff; padding:42px 0;">
    <div class="container">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
            <div>
                <span class="badge" style="background:#FF7A18; color:#fff; font-weight:700; margin-bottom:10px;">QUIZWIZ &amp; AIVERSE STORE</span>
                <h1 style="margin:0; font-size:32px; color:#fff;">Explore Courses &amp; Test Series</h1>
                <p style="margin:8px 0 0; color:#CBD5E1; font-size:15px;">Instant enrollment with Razorpay. Access timed tests, study notes, and live classes in one dashboard.</p>
            </div>
            <div style="display:flex; gap:10px;">
                <a href="/quizwiz/daily-quiz" class="btn btn-outline-light">⚡ Today's Daily Quiz</a>
                <a href="/quizwiz/puzzles" class="btn btn-outline-light">🧩 Brain Puzzles</a>
            </div>
        </div>
    </div>
</section>

<section class="section-sm">
    <div class="container">
        <div style="display:flex; gap:12px; margin-bottom:24px; flex-wrap:wrap; align-items:center; justify-content:space-between;">
            <input type="text" id="courseSearch" class="form-control" placeholder="Search courses (e.g., MATH.AI, BPSC, Current Affairs)..." style="max-width:380px;" oninput="filterCourses()">
            <div class="muted" style="font-size:14px;">Showing <strong><?= count($courses) ?></strong> published courses</div>
        </div>

        <?php if (empty($courses)): ?>
            <div class="card" style="padding:40px; text-align:center;">
                <h3 style="margin:0 0 8px;">No courses published yet</h3>
                <p class="muted" style="margin:0;">School admins can publish courses from <code>/school/courses</code>.</p>
            </div>
        <?php else: ?>
            <div id="courseGrid" style="display:grid; grid-template-columns:repeat(auto-fill, minmax(290px, 1fr)); gap:20px;">
                <?php foreach ($courses as $c): ?>
                    <?php
                        $cid = (int)$c['id'];
                        $price = (float)($c['fee'] ?? $c['price'] ?? 0);
                        $mrp = (float)($c['original_price'] ?? 0);
                        $isEnrolled = in_array($cid, $enrolledIds, true);
                        $thumb = $c['thumbnail_url'] ?? $c['banner_url'] ?? '';
                    ?>
                    <div class="card course-card" data-title="<?= Helper::e(strtolower($c['title'] ?? '')) ?>" style="display:flex; flex-direction:column; overflow:hidden; padding:0;">
                        <?php if ($thumb): ?>
                            <img src="<?= Helper::e($thumb) ?>" alt="<?= Helper::e($c['title']) ?>" style="width:100%; height:165px; object-fit:cover;">
                        <?php else: ?>
                            <div style="height:165px; background:linear-gradient(135deg,#FF7A18,#F59E0B); display:flex; align-items:center; justify-content:center; color:#fff; font-size:38px; font-weight:800;">
                                📚
                            </div>
                        <?php endif; ?>
                        <div style="padding:18px; flex:1; display:flex; flex-direction:column;">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                                <span class="badge badge-primary"><?= Helper::e($c['category'] ?? 'Course') ?></span>
                                <?php if ($isEnrolled): ?>
                                    <span class="badge badge-success">Enrolled ✓</span>
                                <?php endif; ?>
                            </div>
                            <h3 style="margin:0 0 8px; font-size:18px;"><?= Helper::e($c['title']) ?></h3>
                            <p class="muted" style="font-size:13px; margin:0 0 16px; flex:1;"><?= Helper::e(mb_strimwidth((string)($c['description'] ?? ''), 0, 110, '...')) ?></p>
                            <div style="display:flex; align-items:center; justify-content:space-between; border-top:1px solid var(--il-border); padding-top:14px;">
                                <div>
                                    <?php if ($price > 0): ?>
                                        <span style="font-size:20px; font-weight:800; color:var(--il-text);">₹<?= number_format($price, 0) ?></span>
                                        <?php if ($mrp > $price): ?>
                                            <span class="muted" style="text-decoration:line-through; font-size:13px; margin-left:6px;">₹<?= number_format($mrp, 0) ?></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="font-size:18px; font-weight:800; color:#16A34A;">FREE</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($isEnrolled): ?>
                                    <a href="/student/assessments" class="btn btn-sm btn-outline-primary">Open Portal →</a>
                                <?php elseif (!$user): ?>
                                    <a href="/login?redirect=/courses" class="btn btn-sm btn-primary">Login to Enroll</a>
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
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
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
                    window.location.reload();
                } else {
                    alert(vData.error || 'Verification failed');
                }
            },
            modal: {
                ondismiss: function () {
                    btn.disabled = false;
                    btn.innerText = orig;
                }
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
