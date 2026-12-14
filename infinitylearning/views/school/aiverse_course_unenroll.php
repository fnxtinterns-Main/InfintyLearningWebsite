<?php
declare(strict_types=1);

use App\Auth;
use App\Aiverse;
use App\Helper;
use App\Session;

Session::start();
Auth::requireSchoolAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Helper::redirect('/school/courses');
}

if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Invalid security token.');
    Helper::redirect('/school/courses');
}

$studentUserId = (int)($_POST['student_user_id'] ?? 0);
$courseId = !empty($_POST['course_id']) ? (int)$_POST['course_id'] : null;
$feeId = !empty($_POST['fee_id']) ? (int)$_POST['fee_id'] : null;

if (!$studentUserId && !$feeId) {
    Session::flash('error', 'Missing scholar or fee identifier.');
    Helper::redirect('/school/courses');
}

$schoolId = (int)(Auth::schoolId() ?? 0);
try {
    $courseTitle = 'Course';
    if ($courseId) {
        $course = Aiverse::getCourse($courseId);
        if (!$course || (!Auth::isSuperAdmin() && (int)($course['school_id'] ?? 0) !== $schoolId)) {
            Session::flash('error', 'Course not found or access denied.');
            Helper::redirect('/school/courses');
        }
        $courseTitle = $course['title'] ?? 'Course';
    }
    if (!Auth::isSuperAdmin() && $studentUserId > 0) {
        $sChk = \App\Database::connect()->prepare("SELECT 1 FROM users WHERE id = ? AND school_id = ? LIMIT 1");
        $sChk->execute([$studentUserId, $schoolId]);
        if (!$sChk->fetch()) {
            Session::flash('error', 'Scholar does not belong to your school.');
            Helper::redirect('/school/courses');
        }
    }
    
    $success = Aiverse::unenrollStudent($studentUserId, $courseId, $feeId);
    if ($success) {
        Session::flash('success', 'Scholar successfully removed from ' . $courseTitle . ' and their course fee record was updated.');
    } else {
        Session::flash('error', 'Scholar was not enrolled or fee was already cleared.');
    }
} catch (\Throwable $e) {
    error_log('Admin unenroll error: ' . $e->getMessage());
    Session::flash('error', 'Failed to remove scholar.');
}

$redirect = $_POST['redirect_to'] ?? '/school/courses';
if (!is_string($redirect) || !str_starts_with($redirect, '/school')) {
    $redirect = '/school/courses';
}
Helper::redirect($redirect);
