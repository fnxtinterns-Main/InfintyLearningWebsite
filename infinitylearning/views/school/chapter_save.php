<?php
declare(strict_types=1);

use App\Auth;
use App\Aiverse;
use App\Helper;
use App\School;
use App\Session;

Session::start();
Auth::requireRole('admin', 'teacher');
$user = Auth::user();
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : 0;
if (($user['role'] ?? '') === 'teacher' && !School::isMathAI($schoolId)) {
    http_response_code(403);
    die('Access denied.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Invalid request.');
    Helper::redirect('/school/courses');
}

$courseId = (int)($_POST['course_id'] ?? 0);
$title = trim((string)($_POST['title'] ?? ''));
if ($courseId <= 0 || $title === '') {
    Session::flash('error', 'Course and chapter title are required.');
    Helper::redirect('/school/courses');
}
$course = Aiverse::getCourse($courseId);
if (!$course || (!Auth::isSuperAdmin() && (int)($course['school_id'] ?? 0) !== $schoolId)) {
    Session::flash('error', 'Course not found or access denied.');
    Helper::redirect('/school/courses');
}

try {
    Aiverse::saveChapter([
        'course_id'       => $courseId,
        'school_id'       => $schoolId ?: null,
        'teacher_user_id' => (int)$user['id'],
        'title'           => $title,
        'description'     => $_POST['description'] ?? '',
        'class_date'      => $_POST['class_date'] ?? '',
        'ticket_price'    => (float)($_POST['ticket_price'] ?? 0),
        'assessment_id'   => !empty($_POST['assessment_id']) ? (int)$_POST['assessment_id'] : null,
        'display_order'   => (int)($_POST['display_order'] ?? 0),
    ]);
    Session::flash('success', 'Chapter ticket "' . $title . '" added!');
} catch (\Throwable $e) {
    Session::flash('error', 'Failed to save chapter: ' . $e->getMessage());
}

Helper::redirect('/school/courses');
