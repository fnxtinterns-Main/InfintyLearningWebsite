<?php
use App\Auth;
use App\Helper;
use App\Aiverse;
use App\Database;
use App\Session;

Auth::requireRole('student');
$user = Auth::user();
$studentId = (int)$user['id'];
$schoolId  = (int)($user['school_id'] ?? 0);

$db = Database::connect();

// Only Starred / Featured courses in FIFO order (first starred, first shown)
$featuredCourses = Aiverse::getCourses('published', $schoolId, true, true);

// Enrolled courses & quizzes inside those courses
$enrollments = Aiverse::getStudentEnrollments($studentId);
$enrolledIds = array_map('intval', array_column($enrollments, 'course_id'));

$courseQuizzes = [];
if (!empty($enrolledIds)) {
    $in = implode(',', array_fill(0, count($enrolledIds), '?'));
    $qStmt = $db->prepare("
        SELECT id, course_id, folder_name, title, duration_minutes, per_question_seconds, total_marks
        FROM academic_assessments
        WHERE course_id IN ($in) AND status = 'published'
        ORDER BY COALESCE(folder_name, 'General') ASC, id ASC
    ");
    $qStmt->execute($enrolledIds);
    foreach ($qStmt->fetchAll() as $qz) {
        $courseQuizzes[(int)$qz['course_id']][$qz['folder_name'] ?: 'General'][] = $qz;
    }
}

$pageTitle = 'QuizWiz Student Dashboard — Infinity Learning';
require VIEW_PATH . '/layouts/header.php';
?>
<section class="section-sm">
    <div class="container">
        <div class="dashboard-header" style="margin-bottom:22px;">
            <div>
                <span class="kicker">⚡ QUIZWIZ STUDENT PORTAL</span>
                <h1 style="margin:2px 0 0;">Welcome back, <?= Helper::e($user['email']) ?></h1>
                <p class="muted">Featured courses (FIFO), your enrolled test folders, and daily free quizzes.</p>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="/quizwiz/courses" class="btn btn-primary">🛒 Browse All Store Courses</a>
                <a href="/quizwiz/daily-quiz" class="btn btn-outline-primary">⚡ Free Daily Quiz</a>
                <a href="/quizwiz/puzzles" class="btn btn-outline-secondary">🧩 Brain Puzzles</a>
            </div>
        </div>

        <!-- STARRED / FEATURED COURSES (FIFO ORDER) -->
        <h2 style="font-size:1.25rem; margin:0 0 12px;">⭐ Featured Courses</h2>
        <?php if (empty($featuredCourses)): ?>
            <div class="card" style="padding:24px; margin-bottom:24px;">
                <p class="muted" style="margin:0;">No starred courses yet. Visit the <a href="/quizwiz/courses">QuizWiz Store</a> to browse all courses.</p>
            </div>
        <?php else: ?>
            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(280px, 1fr)); gap:16px; margin-bottom:28px;">
                <?php foreach ($featuredCourses as $c): ?>
                    <?php
                        $cid = (int)$c['id'];
                        $price = Aiverse::effectiveFee($c);
                        $isEnrolled = in_array($cid, $enrolledIds, true);
                    ?>
                    <div class="card" style="padding:18px; display:flex; flex-direction:column;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                            <span class="badge" style="background:#FEF3C7; color:#92400E;">⭐ Featured</span>
                            <span class="badge badge-primary"><?= Helper::e($c['duration'] ?? 'Test Series') ?></span>
                        </div>
                        <h3 style="margin:0 0 6px; font-size:17px;"><?= Helper::e($c['title']) ?></h3>
                        <p class="muted" style="font-size:13px; flex:1; margin:0 0 14px;"><?= Helper::e($c['tagline'] ?: '') ?></p>
                        <div style="display:flex; justify-content:space-between; align-items:center; border-top:1px solid var(--il-border); padding-top:12px;">
                            <strong><?= $price > 0 ? '₹' . number_format($price, 2) : 'FREE' ?></strong>
                            <?php if ($isEnrolled): ?>
                                <span class="badge badge-success">Enrolled ✓</span>
                            <?php else: ?>
                                <a href="/quizwiz/courses" class="btn btn-sm btn-primary">Enroll Now →</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- ENROLLED COURSES & QUIZ FOLDERS -->
        <?php if (!empty($enrollments)): ?>
            <h2 style="font-size:1.25rem; margin:0 0 12px;">📂 My Enrolled Courses &amp; Quizzes</h2>
            <div style="display:grid; gap:16px; margin-bottom:28px;">
                <?php foreach ($enrollments as $en): ?>
                    <?php $cid = (int)$en['course_id']; $folders = $courseQuizzes[$cid] ?? []; ?>
                    <div class="card" style="padding:18px;">
                        <h3 style="margin:0 0 10px; font-size:17px;"><?= Helper::e($en['course_title']) ?></h3>
                        <?php if (empty($folders)): ?>
                            <p class="muted" style="margin:0; font-size:13px;">No quizzes added to this course yet.</p>
                        <?php else: ?>
                            <?php foreach ($folders as $fname => $qList): ?>
                                <div style="margin-bottom:10px;">
                                    <div style="font-weight:700; font-size:13px; color:var(--il-primary); margin-bottom:6px;">📁 <?= Helper::e($fname) ?></div>
                                    <div style="display:grid; gap:6px;">
                                        <?php foreach ($qList as $q): ?>
                                            <div style="display:flex; justify-content:space-between; align-items:center; padding:8px 12px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:8px;">
                                                <div>
                                                    <strong><?= Helper::e($q['title']) ?></strong>
                                                    <span class="muted" style="font-size:12px; margin-left:8px;">⏱ <?= (int)$q['duration_minutes'] ?>m<?= !empty($q['per_question_seconds']) ? ' · ' . (int)$q['per_question_seconds'] . 's/q' : '' ?></span>
                                                </div>
                                                <a href="/student/assessment/take?id=<?= (int)$q['id'] ?>" class="btn btn-xs btn-primary">Start Quiz →</a>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- FREE QUIZ SECTION -->
        <div class="card" style="padding:22px; background:linear-gradient(135deg,#1E1B4B,#312E81); color:#fff;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px;">
                <div>
                    <span class="badge" style="background:#FF7A18; color:#fff; margin-bottom:6px;">FREE QUIZ</span>
                    <h3 style="margin:0; color:#fff;">Today's Free Daily Quiz &amp; Brain Gym</h3>
                    <p style="margin:4px 0 0; color:#C7D2FE; font-size:13.5px;">Practice daily with 45-second timed questions and lateral thinking puzzles.</p>
                </div>
                <div style="display:flex; gap:10px;">
                    <a href="/quizwiz/daily-quiz" class="btn btn-primary">Play Free Quiz →</a>
                    <a href="/quizwiz/puzzles" class="btn" style="background:rgba(255,255,255,0.14); color:#fff; border:1px solid rgba(255,255,255,0.35);">Brain Puzzles</a>
                </div>
            </div>
        </div>
    </div>
</section>
<?php require VIEW_PATH . '/layouts/footer.php'; ?>
