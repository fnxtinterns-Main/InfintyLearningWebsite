<?php
declare(strict_types=1);

use App\Auth;
use App\Aiverse;
use App\Helper;
use App\School;
use App\Session;
use App\Uploader;

Session::start();
$schoolId = Auth::requireSchoolAdmin();
$isQuizWiz = School::isQuizWiz($schoolId);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Helper::redirect('/school/courses');
}

if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Invalid security token.');
    Helper::redirect('/school/courses');
}

$courseId = !empty($_POST['course_id']) ? (int)$_POST['course_id'] : null;
$data = $_POST;
$data['school_id'] = $isQuizWiz ? $schoolId : null;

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
