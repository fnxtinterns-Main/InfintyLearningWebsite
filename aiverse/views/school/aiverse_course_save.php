<?php
declare(strict_types=1);

use App\Auth;
use App\Aiverse;
use App\Helper;
use App\School;
use App\Session;
use App\Uploader;

Session::start();
Auth::requireRole('admin', 'teacher');
$user = Auth::user();
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : 0;
$isQuizWiz = School::isQuizWiz($schoolId);
$isMathAI = School::isMathAI($schoolId);
if (($user['role'] ?? '') === 'teacher' && !$isMathAI) {
    http_response_code(403);
    die('Access denied.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Helper::redirect('/school/courses');
}

if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Invalid security token.');
    Helper::redirect('/school/courses');
}

$courseId = !empty($_POST['course_id']) ? (int)$_POST['course_id'] : null;
if ($courseId) {
    $existing = Aiverse::getCourse($courseId);
    if (!$existing || (!Auth::isSuperAdmin() && (int)($existing['school_id'] ?? 0) !== $schoolId)) {
        Session::flash('error', 'Course not found or access denied.');
        Helper::redirect('/school/courses');
    }
    if (($_POST['action'] ?? '') === 'toggle_status') {
        $nextStatus = (($existing['status'] ?? 'published') === 'published') ? 'archived' : 'published';
        \App\Database::connect()->prepare("UPDATE aiverse_courses SET status = ? WHERE id = ?")->execute([$nextStatus, $courseId]);
        Session::flash('success', $nextStatus === 'archived'
            ? 'Course deactivated (visible on store, purchases disabled).'
            : 'Course activated and open for enrollment!');
        Helper::redirect('/school/courses');
    }
}
$data = $_POST;
$data['school_id'] = ($isQuizWiz || $isMathAI) ? $schoolId : null;

if (!empty($_FILES['thumbnail']['tmp_name'])) {
    try {
        $thumbPath = Uploader::image($_FILES['thumbnail'], 'courses');
        if ($thumbPath) {
            $data['thumbnail_url'] = $thumbPath;
        }
    } catch (\Throwable $e) {
        Session::flash('error', 'Thumbnail upload error: ' . $e->getMessage());
        Helper::redirect('/school/courses');
    }
}

try {
    $id = Aiverse::saveCourse($data, $courseId);
    Session::flash('success', $courseId ? 'Course updated successfully.' : 'New Course published successfully!');
} catch (\Throwable $e) {
    error_log('Aiverse course save error: ' . $e->getMessage());
    Session::flash('error', 'Failed to save course: ' . $e->getMessage());
}

Helper::redirect('/school/courses');
