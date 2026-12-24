<?php
use App\Auth;
use App\Helper;
use App\Aiverse;
use App\Database;
use App\AcademicAssessment;

Auth::requireRole('student');
$user = Auth::user();
$studentId = (int)$user['id'];
$schoolId  = (int)($user['school_id'] ?? 0);
$student   = Auth::findStudentByUserId($studentId);
$displayName = trim((string)($student['full_name'] ?? '')) ?: $user['email'];

Aiverse::ensureSchema();
AcademicAssessment::ensureTable();
$db = Database::connect();

$courses = Aiverse::getCourses('published', $schoolId, false, true);
$enrollments = Aiverse::getStudentEnrollments($studentId);
$enrolledCourseIds = array_map('intval', array_column($enrollments, 'course_id'));

$ceStmt = $db->prepare("SELECT chapter_id FROM chapter_enrollments WHERE student_user_id = ?");
$ceStmt->execute([$studentId]);
$enrolledChapterIds = array_map('intval', $ceStmt->fetchAll(PDO::FETCH_COLUMN));

$pageTitle = 'mathAI Student Portal — Infinity Learning';
require \App\Helper::view('layouts/header.php');
?>
<section class="section-sm">
    <div class="container">
        <div class="dashboard-header" style="margin-bottom:22px;">
            <div>
                <span class="kicker">📐 mathAI STUDENT PORTAL</span>
                <h1 style="margin:2px 0 0;">Welcome back, <?= Helper::e($displayName) ?></h1>
                <p class="muted">Explore courses, unlock individual chapters with Razorpay tickets, and complete class revision tests.</p>
            </div>
        </div>

        <?php if (empty($courses)): ?>
            <div class="card" style="padding:36px; text-align:center;">
                <h3 style="margin:0 0 8px;">No mathAI courses published yet</h3>
                <p class="muted" style="margin:0;">Admins or teachers can add courses and chapter tickets from <code>/school/courses</code>.</p>
            </div>
        <?php else: ?>
            <div style="display:grid; gap:22px;">
                <?php foreach ($courses as $c): ?>
                    <?php
                        $cid = (int)$c['id'];
                        $hasFullCourse = in_array($cid, $enrolledCourseIds, true);
                        $courseFee = Aiverse::effectiveFee($c);
                        $chapters = Aiverse::getCourseChapters($cid);
                    ?>
                    <div class="card" style="padding:22px;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:14px; border-bottom:1px solid var(--il-border); padding-bottom:14px; margin-bottom:16px;">
                            <div>
                                <div style="display:flex; align-items:center; gap:8px; margin-bottom:4px;">
                                    <span class="badge badge-primary"><?= Helper::e($c['duration'] ?? 'Course') ?></span>
                                    <?php if ($hasFullCourse): ?>
                                        <span class="badge badge-success">Full Course Unlocked ✓</span>
                                    <?php endif; ?>
                                </div>
                                <h2 style="margin:0; font-size:20px;"><?= Helper::e($c['title']) ?></h2>
                                <p class="muted" style="margin:4px 0 0; font-size:13.5px;"><?= Helper::e($c['tagline'] ?: $c['overview']) ?></p>
                            </div>
                            <?php if (!$hasFullCourse && $courseFee > 0): ?>
                                <button type="button" class="btn btn-primary" onclick="buyMathAI({ courseId: <?= $cid ?>, btn: this })">
                                    Buy Full Course — ₹<?= number_format($courseFee, 2) ?>
                                </button>
                            <?php endif; ?>
                        </div>

                        <h4 style="margin:0 0 10px; font-size:14px; text-transform:uppercase; color:var(--il-muted);">Chapter-wise Breakdown</h4>
                        <?php if (empty($chapters)): ?>
                            <p class="muted" style="margin:0; font-size:13px;">Chapters will be added by your teacher soon.</p>
                        <?php else: ?>
                            <div style="display:grid; gap:10px;">
                                <?php foreach ($chapters as $idx => $ch): ?>
                                    <?php
                                        $chid = (int)$ch['id'];
                                        $unlocked = $hasFullCourse || in_array($chid, $enrolledChapterIds, true) || ((float)$ch['ticket_price'] <= 0);
                                    ?>
                                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; padding:12px 14px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:10px;">
                                        <div>
                                            <strong>Chapter <?= $idx + 1 ?>: <?= Helper::e($ch['title']) ?></strong>
                                            <?php if ($unlocked): ?>
                                                <div class="muted" style="font-size:12.5px; margin-top:2px;">
                                                    <?= !empty($ch['class_date']) ? '📅 ' . Helper::e($ch['class_date']) . ' · ' : '' ?>
                                                    <?= Helper::e($ch['description'] ?: 'Class materials unlocked') ?>
                                                </div>
                                            <?php else: ?>
                                                <div class="muted" style="font-size:12px; margin-top:2px;">
                                                    <?= !empty($ch['class_date']) ? '📅 ' . Helper::e($ch['class_date']) . ' · ' : '' ?>
                                                    🔒 Join this chapter to view teacher notes &amp; take the revision exam.
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                        <div style="display:flex; gap:8px; align-items:center;">
                                            <?php if ($unlocked): ?>
                                                <?php if (!empty($ch['assessment_id'])): ?>
                                                    <a href="/student/assessment/take?id=<?= (int)$ch['assessment_id'] ?>" class="btn btn-sm btn-primary">Take Revision Exam →</a>
                                                <?php else: ?>
                                                    <span class="badge badge-success">Unlocked ✓</span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-sm btn-primary" onclick="buyMathAI({ chapterId: <?= $chid ?>, btn: this })">
                                                    Join Now — ₹<?= number_format((float)$ch['ticket_price'], 2) ?>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
async function buyMathAI({ courseId = 0, chapterId = 0, btn }) {
    const orig = btn.innerText;
    btn.disabled = true;
    btn.innerText = 'Starting...';
    try {
        const res = await fetch('/payment/create-order', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ course_id: courseId, chapter_id: chapterId })
        });
        const order = await res.json();
        if (!order.success) {
            alert(order.error || 'Could not initiate payment.');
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
                        chapter_id: chapterId,
                        amount: order.amount_inr
                    })
                });
                const vData = await vRes.json();
                if (vData.success) {
                    window.location.reload();
                } else {
                    alert(vData.error || 'Verification failed');
                    btn.disabled = false;
                    btn.innerText = orig;
                }
            },
            modal: { ondismiss: () => { btn.disabled = false; btn.innerText = orig; } }
        });
        rzp.open();
    } catch (e) {
        alert('Network error starting Razorpay.');
        btn.disabled = false;
        btn.innerText = orig;
    }
}
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>
