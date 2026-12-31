<?php
declare(strict_types=1);

// ---- Maintenance Break fallback for 403, 500, and fatal errors ----
if (!function_exists('render_maintenance_break')) {
    function render_maintenance_break(): void {
        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: 300');
        }
        $maintenanceFile = __DIR__ . '/maintenance.html';
        if (file_exists($maintenanceFile)) {
            readfile($maintenanceFile);
        } else {
            echo '<!DOCTYPE html><html><head><title>Maintenance Break - Infinity Learning</title></head><body style="font-family:sans-serif;text-align:center;padding:50px;"><h1>Maintenance Break</h1><p>We are currently updating our systems. Please check back shortly.</p></body></html>';
        }
        exit;
    }
}

set_exception_handler(function (\Throwable $e) {
    error_log("Unhandled exception: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    render_maintenance_break();
});

register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log("Fatal shutdown error: " . $error['message'] . " in " . $error['file'] . ":" . $error['line']);
        render_maintenance_break();
    }
});

// ---- Path to shared core folder (prefer one level up outside public_html, fallback if inside) ----
if (is_dir(__DIR__ . '/../shared')) {
    define('APP_ROOT', __DIR__ . '/../shared');
} elseif (is_dir(__DIR__ . '/shared')) {
    define('APP_ROOT', __DIR__ . '/shared');
} else {
    define('APP_ROOT', dirname(__DIR__) . '/shared');
}

if (!file_exists(APP_ROOT . '/config/constants.php') || !file_exists(APP_ROOT . '/src/autoload.php')) {
    render_maintenance_break();
}

require_once APP_ROOT . '/config/constants.php';
require_once APP_ROOT . '/src/autoload.php';
\App\ErrorMonitor::register('render_maintenance_break');

// ---- Error display: OFF in production ----
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

use App\Session;
use App\Helper;

// ---- Set timezone from config ----
$config = require APP_ROOT . '/config/config.php';
date_default_timezone_set($config['app']['timezone']);

Session::start();

// ---- Parse URI safely (fixes the rtrim() null error) ----
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$uri = parse_url($requestUri, PHP_URL_PATH) ?: '/';
$uri = rtrim($uri, '/') ?: '/';
$host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$qs = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';

// Redirect legacy main-domain /quizwiz/* and /futurenxt/* GET URLs to dedicated subdomains
if (($host === 'infintylearning.net' || $host === 'www.infintylearning.net') && ($method === 'GET' || $method === 'HEAD')) {
    if ($uri === '/quizwiz' || $uri === '/quizwiz/courses' || $uri === '/quizwiz/store') {
        header('Location: https://quizwiz.infintylearning.net/' . $qs, true, 301);
        exit;
    }
    if (str_starts_with($uri, '/quizwiz/')) {
        header('Location: https://quizwiz.infintylearning.net' . substr($uri, 8) . $qs, true, 301);
        exit;
    }
    if ($uri === '/futurenxt') {
        header('Location: https://futurenxt.infintylearning.net/' . $qs, true, 301);
        exit;
    }
    if (str_starts_with($uri, '/futurenxt/')) {
        header('Location: https://futurenxt.infintylearning.net' . substr($uri, 10) . $qs, true, 301);
        exit;
    }
}

$routes = [
    '/health'     => '/../public_html/health.php',
    '/healthz'    => '/../public_html/health.php',
    // Public
    '/'           => '/views/home.php',
    '/about'      => '/views/about.php',
    '/contact'    => '/views/contact.php',
    '/privacy'    => '/views/privacy.php',
    '/terms'      => '/views/terms.php',
    '/refund-policy'         => '/views/refund_policy.php',
    '/cancellation-policy'   => '/views/refund_policy.php',
    '/refunds'               => '/views/refund_policy.php',
    '/data-request'          => '/views/data_request.php',
    '/privacy-request'       => '/views/data_request.php',
    '/unsubscribe'           => '/views/unsubscribe.php',
    '/subprocessors'         => '/views/subprocessors.php',
    '/dpa'                   => '/views/dpa.php',
    '/open-source-licenses'  => '/views/open_source_licenses.php',
    '/activities' => '/views/activities/index.php',
    '/activity'   => '/views/activities/show.php',
    '/lessons'    => '/views/lessons/index.php',
    '/lesson'     => '/views/lessons/show.php',
    '/quizwiz/courses'    => '/views/quizwiz/store.php',
    '/quizwiz/store'      => '/views/quizwiz/store.php',
    '/quizwiz/daily-quiz'   => '/views/quizwiz/daily_quiz.php',
    '/quizwiz/puzzles'      => '/views/quizwiz/puzzles.php',
    '/natt-report'          => '/views/quizwiz/natt_report.php',
    '/written-communication'        => '/views/quizwiz/written_comm_exam.php',
    '/written-communication/report' => '/views/quizwiz/written_comm_report.php',
    '/written-communication/review' => '/views/quizwiz/written_comm_review.php',
    '/all-india-quiz-championship-2027'                 => '/views/quizwiz/aiqc_program.php',
    '/all-india-quiz-championship-2027/verify-purchase' => '/views/quizwiz/aiqc_verify.php',
    '/all-india-quiz-championship-2027/document'        => '/views/quizwiz/aiqc_document.php',
    '/course-banner'                                    => '/views/quizwiz/course_banner.php',
    '/purchase-receipt'                                 => '/views/quizwiz/purchase_receipt.php',
    '/counseling'         => '/views/counseling/landing.php',
    '/counseling/apply'   => '/views/counseling/apply.php',

    // Auth
    '/register'   => '/views/auth/register.php',
    '/verify-otp' => '/views/auth/verify_otp.php',
    '/login'      => '/views/auth/login.php',
    '/logout'     => '/views/auth/logout_redirect.php',
    '/forgot'     => '/views/auth/forgot_password.php',
    '/reset'      => '/views/auth/reset_password.php',

    // Logged in
    '/dashboard'        => '/views/dashboard_router.php',
    '/profile'          => '/views/profile/edit.php',
    '/student'          => '/views/student/profile_public.php',
    '/pending-approval' => '/views/pending_approval.php',
    '/my-certificates'  => '/views/student/my_certificates.php',
    '/my-counseling'      => '/views/student/my_counseling.php',

    // Chess Academy (Rising Rooks)
    '/chess'                        => '/views/chess/hub.php',
    '/chess/play'                   => '/views/chess/play.php',
    '/chess/bots'                   => '/views/chess/bots.php',
    '/chess/history'                => '/views/chess/history.php',
    '/chess/puzzles'                => '/views/chess/puzzles.php',
    '/chess/study'                  => '/views/chess/study.php',
    '/chess/live'                   => '/views/chess/live.php',

    // School admin panel
    '/school'                       => '/views/school/dashboard.php',
    '/school/teacher-notes'         => '/views/school/teacher_notes.php',
    '/admin/teacher-notes'          => '/views/school/teacher_notes.php',
    '/school/chess'                 => '/views/school/chess.php',
    '/school/teachers'              => '/views/school/teachers.php',
    '/school/students'              => '/views/school/students.php',
    '/school/batches'               => '/views/school/batches.php',
    '/school/activities'            => '/views/school/activities.php',
    '/school/activities/new'        => '/views/admin/activity_form.php',
    '/school/lessons'               => '/views/school/lessons.php',
    '/school/lessons/new'           => '/views/admin/lesson_form.php',
    '/school/announcements'         => '/views/school/announcements.php',
    '/school/certificates'          => '/views/admin/certificates.php',
    '/school/counseling'         => '/views/school/counseling.php',
    '/school/counseling-detail'  => '/views/school/counseling_detail.php',
    '/school/fees'               => '/views/school/fees.php',
    '/school/courses'            => '/views/school/aiverse_courses.php',
    '/school/courses/save'       => '/views/school/aiverse_course_save.php',
    '/school/courses/delete'     => '/views/school/aiverse_course_delete.php',
    '/school/courses/unenroll'   => '/views/school/aiverse_course_unenroll.php',
    '/school/courses/upload-quiz' => '/views/quizwiz/course_quiz_upload.php',
    '/school/courses/chapter-save' => '/views/school/chapter_save.php',
    '/school/courses/notify'       => '/views/school/aiverse_course_notify.php',
    '/school/bundles'            => '/views/school/aiverse_bundles.php',
    '/school/bundles/save'       => '/views/school/aiverse_bundle_save.php',
    '/school/bundles/delete'     => '/views/school/aiverse_bundle_delete.php',
    '/school/banners'            => '/views/school/aiverse_banners.php',
    '/school/banners/save'       => '/views/school/aiverse_banner_save.php',
    '/school/banners/delete'     => '/views/school/aiverse_banner_delete.php',
    '/school/banners/toggle'     => '/views/school/aiverse_banner_toggle.php',
    '/school/timetable'          => '/views/school/timetable.php',
    '/school/branding'           => '/views/school/branding.php',
    '/school/results'            => '/views/school/results.php',

    // AIverse
    '/aiverse/enroll'            => '/views/aiverse/enroll_handler.php',
    '/aiverse/enroll-bundle'     => '/views/aiverse/enroll_bundle_handler.php',
    '/aiverse/unenroll'          => '/views/aiverse/unenroll_handler.php',

    // Razorpay Payments Gateway
    '/payment/create-order'      => '/views/payment/razorpay_create_order.php',
    '/payment/verify'            => '/views/payment/razorpay_verify.php',
    '/payment/webhook'           => '/views/payment/razorpay_webhook.php',

    // Quiz-Wiz Table Importer
    '/teacher/quizwiz/import'    => '/views/quizwiz/import_handler.php',
    '/quizwiz/upload-quiz'       => '/views/quizwiz/course_quiz_upload.php',

    // Teacher
    '/teacher'                      => '/views/teacher/dashboard.php',
    '/teacher/dashboard'            => '/views/teacher/dashboard.php',
    '/teacher/notes'                => '/views/teacher/notes.php',
    '/teacher/reports'              => '/views/teacher/reports.php',
    '/teacher/settings'             => '/views/teacher/reports.php',
    '/teacher/import'               => '/views/teacher/import_students.php',
    '/teacher/chess'                => '/views/teacher/chess.php',
    '/teacher/batches'              => '/views/teacher/batches.php',
    '/teacher/batch'                => '/views/teacher/batch_view.php',
    '/teacher/batch/new'            => '/views/teacher/batch_form.php',
    '/teacher/batch/edit'           => '/views/teacher/batch_form.php',
    '/teacher/attendance'           => '/views/teacher/attendance.php',
    '/teacher/batch/attendance'     => '/views/teacher/attendance.php',
    '/teacher/batch/import'         => '/views/teacher/import_students.php',
    '/teacher/questions'            => '/views/teacher/question_bank.php',
    '/teacher/courses'              => '/views/school/aiverse_courses.php',
    '/teacher/assessments'          => '/views/teacher/assessments.php',
    '/teacher/marks'                => '/views/teacher/marks_entry.php',
    '/teacher/assessment/new'       => '/views/teacher/assessment_form.php',
    '/teacher/assessment/submissions' => '/views/teacher/assessment_submissions.php',
    '/teacher/fees'                 => '/views/teacher/fees.php',
    '/teacher/timetable'            => '/views/teacher/timetable.php',
    '/teacher/doubts'               => '/views/teacher/doubts.php',
    '/teacher/assignments'          => '/views/teacher/assignments.php',
    '/teacher/assign-activity'      => '/views/teacher/assign_activity.php',
    '/teacher/assign-activity/edit' => '/views/teacher/assign_activity.php',
    '/teacher/analytics'            => '/views/teacher/analytics.php',
    '/teacher/activity_results'     => '/views/teacher/activity_results.php',
    '/teacher/lessons'              => '/views/teacher/lessons.php',
    '/teacher/lessons/new'          => '/views/admin/lesson_form.php',
    '/teacher/lessons/edit'         => '/views/admin/lesson_form.php',
    '/teacher/counseling'         => '/views/teacher/counseling.php',
    '/teacher/counseling-detail'  => '/views/teacher/counseling_detail.php',

    // Student & Live Extras
    '/student/dashboard'            => '/views/student/dashboard.php',
    '/student/assessments'          => '/views/student/assessments.php',
    '/student/assessment/take'      => '/views/student/assessment_take.php',
    '/student/fees'                 => '/views/student/fees.php',
    '/student/timetable'            => '/views/student/timetable.php',
    '/student/doubts'               => '/views/student/doubts.php',
    '/student/doubt-portal'         => '/views/student/doubts.php',
    '/student/report-card'          => '/views/school/report_card.php',
    '/student/performance'          => '/views/student/performance_report.php',
    '/school/student-performance'   => '/views/student/performance_report.php',
    '/school/badges'                => '/views/school/badges.php',
    '/student/fee-receipt'          => '/views/school/fee_receipt.php',
    '/student/parent-pass'          => '/views/student/parent_pass.php',
    '/parent-pass'                  => '/views/student/parent_pass.php',
    '/school/fee-receipt'           => '/views/school/fee_receipt.php',
    '/school/report-card'           => '/views/school/report_card.php',
    '/teacher/question-paper'       => '/views/teacher/question_paper.php',
    '/school/question-paper'        => '/views/teacher/question_paper.php',
    '/whiteboard'                   => '/views/whiteboard.php',
    '/live/whiteboard'              => '/views/whiteboard.php',

    // Super admin
    '/admin'                        => '/views/admin/dashboard.php',
    '/admin/chess'                  => '/views/admin/chess.php',
    '/admin/analytics'              => '/views/admin/analytics.php',
    '/admin/schools'                => '/views/admin/schools.php',
    '/admin/teachers'               => '/views/admin/teachers.php',
    '/admin/teacher-view'           => '/views/admin/teacher_view.php',
    '/admin/users'                  => '/views/admin/users.php',
    '/admin/student-view'           => '/views/admin/student_view.php',
    '/admin/batches'                => '/views/admin/batches.php',
    '/admin/activities'             => '/views/admin/activities.php',
    '/admin/activities/new'         => '/views/admin/activity_form.php',
    '/admin/activities/edit'        => '/views/admin/activity_form.php',
    '/admin/announcements'          => '/views/admin/announcements.php',
    '/admin/lessons'                => '/views/admin/lessons.php',
    '/admin/lessons/new'            => '/views/admin/lesson_form.php',
    '/admin/certificates'           => '/views/admin/certificates.php',
    '/admin/aiqc-verification'      => '/views/quizwiz/admin_aiqc_verification.php',
    '/admin/weekly-quizzes'         => '/views/quizwiz/admin_weekly_quizzes.php',
    '/admin/course-purchases'       => '/views/quizwiz/admin_course_purchases.php',
    '/admin/questions'              => '/views/teacher/question_bank.php',
    '/school/questions'             => '/views/teacher/question_bank.php',
    '/school/assessments'           => '/views/teacher/assessments.php',
    '/school/assessment/new'        => '/views/teacher/assessment_form.php',
    '/admin/question-paper'         => '/views/teacher/question_paper.php',

    // FutureNxt Enterprise Portal
    '/futurenxt'                    => '/views/futurenxt/dashboard.php',
    '/futurenxt/login'              => '/views/futurenxt/auth/login.php',
    '/futurenxt/set-password'       => '/views/futurenxt/auth/set_password.php',
    '/futurenxt/dashboard'          => '/views/futurenxt/dashboard.php',
    '/futurenxt/employees'          => '/views/futurenxt/employees/index.php',
    '/futurenxt/employees/view'     => '/views/futurenxt/employees/detail.php',
    '/futurenxt/employees/detail'   => '/views/futurenxt/employees/detail.php',
    '/futurenxt/tasks'              => '/views/futurenxt/tasks/index.php',
    '/futurenxt/daily-updates'      => '/views/futurenxt/daily_updates/index.php',
    '/futurenxt/leaves'             => '/views/futurenxt/leaves/index.php',
    '/futurenxt/wfh'                => '/views/futurenxt/wfh/index.php',
    '/futurenxt/notices'            => '/views/futurenxt/notices/index.php',
    '/futurenxt/announcements'      => '/views/futurenxt/notices/index.php',
    '/futurenxt/profile'            => '/views/futurenxt/profile.php',
];

// ---- Subdomain route overrides ----
if ($host === 'quizwiz.infintylearning.net') {
    $routes = array_merge($routes, [
        '/'            => '/views/quizwiz/store.php',
        '/courses'     => '/views/quizwiz/store.php',
        '/store'       => '/views/quizwiz/store.php',
        '/daily-quiz'  => '/views/quizwiz/daily_quiz.php',
        '/puzzles'             => '/views/quizwiz/puzzles.php',
        '/natt-report'         => '/views/quizwiz/natt_report.php',
        '/written-communication'        => '/views/quizwiz/written_comm_exam.php',
        '/written-communication/report' => '/views/quizwiz/written_comm_report.php',
        '/written-communication/review' => '/views/quizwiz/written_comm_review.php',
        '/all-india-quiz-championship-2027'                 => '/views/quizwiz/aiqc_program.php',
        '/all-india-quiz-championship-2027/verify-purchase' => '/views/quizwiz/aiqc_verify.php',
        '/all-india-quiz-championship-2027/document'        => '/views/quizwiz/aiqc_document.php',
        '/course-banner'                                    => '/views/quizwiz/course_banner.php',
        '/purchase-receipt'                                 => '/views/quizwiz/purchase_receipt.php',
        '/admin/aiqc-verification'                          => '/views/quizwiz/admin_aiqc_verification.php',
        '/admin/weekly-quizzes'                             => '/views/quizwiz/admin_weekly_quizzes.php',
        '/admin/course-purchases'                           => '/views/quizwiz/admin_course_purchases.php',
        '/upload-quiz'         => '/views/quizwiz/course_quiz_upload.php',
    ]);
} elseif ($host === 'futurenxt.infintylearning.net') {
    $routes = array_merge($routes, [
        '/'                 => '/views/futurenxt/dashboard.php',
        '/login'            => '/views/futurenxt/auth/login.php',
        '/set-password'     => '/views/futurenxt/auth/set_password.php',
        '/dashboard'        => '/views/futurenxt/dashboard.php',
        '/employees'        => '/views/futurenxt/employees/index.php',
        '/employees/view'   => '/views/futurenxt/employees/detail.php',
        '/employees/detail' => '/views/futurenxt/employees/detail.php',
        '/tasks'            => '/views/futurenxt/tasks/index.php',
        '/daily-updates'    => '/views/futurenxt/daily_updates/index.php',
        '/leaves'           => '/views/futurenxt/leaves/index.php',
        '/wfh'              => '/views/futurenxt/wfh/index.php',
        '/notices'          => '/views/futurenxt/notices/index.php',
        '/announcements'    => '/views/futurenxt/notices/index.php',
        '/profile'          => '/views/futurenxt/profile.php',
    ]);
}

// ---- Route to view file ----
if ($uri === '/health' || $uri === '/healthz') {
    require __DIR__ . '/health.php';
    exit;
}
// Backward-compatible redirects from legacy /written-comm URLs to canonical /written-communication URLs
$legacyWcRedirects = [
    '/written-comm'        => '/written-communication',
    '/written-comm/report' => '/written-communication/report',
    '/written-comm/review' => '/written-communication/review',
];
if (isset($legacyWcRedirects[$uri])) {
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: ' . $legacyWcRedirects[$uri] . ($qs !== '' ? '?' . $qs : ''), true, 308);
    exit;
}
$routeTarget = isset($routes[$uri]) ? Helper::view(str_replace('/views/', '', $routes[$uri])) : null;
if ($routeTarget && file_exists($routeTarget)) {
    require $routeTarget;
} else {
    http_response_code(404);
    $notFound = Helper::view('404.php');
    if (file_exists($notFound)) {
        require $notFound;
    } else {
        echo '404 Not Found';
    }
}