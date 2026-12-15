<?php
declare(strict_types=1);

use App\Auth;
use App\Aiverse;
use App\Helper;
use App\Session;

Session::start();
Auth::requireRole('student');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Helper::redirect('/dashboard');
}

if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Security token expired. Please try again.');
    Helper::redirect('/dashboard');
}

$user = Auth::user();
$studentId = (int)$user['id'];
$courseId = (int)($_POST['course_id'] ?? 0);
$action = (string)($_POST['action'] ?? 'enroll');

$backUrl = '/dashboard';
$ref = $_SERVER['HTTP_REFERER'] ?? '';
if ($ref && str_starts_with(parse_url($ref, PHP_URL_PATH) ?: '', '/')) {
    $refPath = parse_url($ref, PHP_URL_PATH) . (($q = parse_url($ref, PHP_URL_QUERY)) ? '?' . $q : '');
    $backUrl = $refPath;
}

if (!$courseId) {
    Session::flash('error', 'Invalid course selected.');
    Helper::redirect($backUrl);
}

try {
    $course = Aiverse::getCourse($courseId);
    if (!$course) {
        Session::flash('error', 'Selected course does not exist.');
        Helper::redirect($backUrl);
    }

    if ($action === 'request_slot_change') {
        $requestedSlot = trim((string)($_POST['batch_slot'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));
        Aiverse::requestSlotChange($studentId, $courseId, $requestedSlot, $reason);
        Session::flash('success', '📩 Time-slot change request (' . $requestedSlot . ') sent to Admin for approval.');
        Helper::redirect($backUrl);
    }

    if ($action === 'update_slot') {
        $chosenSlot = trim((string)($_POST['batch_slot'] ?? ''));
        $savedSlot = Aiverse::updateEnrollmentSlot($studentId, $courseId, $chosenSlot);
        Session::flash('success', '🕒 Time slot saved for "' . $course['title'] . '": ' . explode(' (Batch', $savedSlot)[0]);
        Helper::redirect($backUrl);
    }

    if ((float)($course['fee'] ?? 0) > 0) {
        Session::flash('error', 'Please complete payment via Razorpay Checkout to enroll in this course.');
        Helper::redirect($backUrl);
    }

    if (Aiverse::isStudentEnrolled($studentId, $courseId)) {
        Session::flash('info', 'You are already enrolled in "' . $course['title'] . '".');
        Helper::redirect($backUrl);
    }

    $chosenSlot = trim((string)($_POST['batch_slot'] ?? '')) ?: null;
    $enrollment = Aiverse::enrollStudent($studentId, $courseId, 0.0, 'free', true, $chosenSlot);
    if (!empty($enrollment['bogo_granted'])) {
        $freeTitle = $enrollment['bogo_granted']['course_title'] ?? 'Bonus Companion Course';
        Session::flash('success', '🎉 Congratulations! You have enrolled in "' . $course['title'] . '". 🎁 BOGO BONUS: You also received "' . $freeTitle . '" 100% FREE!');
    } else {
        Session::flash('success', '🎉 Congratulations! You have successfully enrolled in "' . $course['title'] . '". Your course account has been initialized.');
    }
} catch (\Throwable $e) {
    error_log('Aiverse enrollment error: ' . $e->getMessage());
    Session::flash('error', 'Unable to complete enrollment: ' . $e->getMessage());
}

Helper::redirect('/dashboard');
