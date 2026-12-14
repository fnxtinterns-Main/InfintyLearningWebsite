<?php
declare(strict_types=1);

$appRoot = is_dir(__DIR__ . '/../../infinitylearning')
    ? __DIR__ . '/../../infinitylearning'
    : __DIR__ . '/../infinitylearning';

define('APP_ROOT', $appRoot);
require_once APP_ROOT . '/config/constants.php';
require_once APP_ROOT . '/src/autoload.php';

use App\{Session, Auth, AcademicAssessment, Helper, Uploader};

Session::start();
Auth::requireRole('student');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Helper::redirect('/student/assessments');
}

if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Invalid submission token.');
    Helper::redirect('/student/assessments');
}

$user = Auth::user();
$studentId = (int)$user['id'];
$assessmentId = (int)($_POST['assessment_id'] ?? 0);
$answers = $_POST['answers'] ?? [];

// Process optional handwritten working photo uploads
$attachments = [];
if (!empty($_FILES['working_photos']['name']) && is_array($_FILES['working_photos']['name'])) {
    foreach ($_FILES['working_photos']['name'] as $qId => $name) {
        if (empty($name)) continue;
        $err = $_FILES['working_photos']['error'][$qId] ?? UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_OK) {
            Session::flash('error', 'Failed to upload working photo for question #' . $qId . '. Please check file size and try again.');
            Helper::redirect('/student/assessment/take?id=' . $assessmentId);
        }
        $singleFile = [
            'name'     => $_FILES['working_photos']['name'][$qId],
            'type'     => $_FILES['working_photos']['type'][$qId],
            'tmp_name' => $_FILES['working_photos']['tmp_name'][$qId],
            'error'    => $err,
            'size'     => $_FILES['working_photos']['size'][$qId],
        ];
        try {
            $doc = Uploader::document($singleFile, 'assessments');
            if (!empty($doc['path'])) {
                $attachments[(string)$qId] = $doc['path'];
            }
        } catch (\Throwable $e) {
            error_log("Upload working photo failed for question {$qId}: " . $e->getMessage());
            Session::flash('error', 'Upload failed for question #' . $qId . ': ' . $e->getMessage());
            Helper::redirect('/student/assessment/take?id=' . $assessmentId);
        }
    }
}

try {
    $res = AcademicAssessment::submitAssessment($assessmentId, $studentId, $answers, $attachments);
    $tabSwitches = max(0, (int)($_POST['tab_switches'] ?? 0));
    if ($tabSwitches > 0) {
        $note = "[Fair-Play Notice: {$tabSwitches} tab switch(es) recorded during test]";
        \App\Database::connect()->prepare("
            UPDATE assessment_submissions
            SET teacher_feedback = TRIM(BOTH '\n' FROM CONCAT(COALESCE(teacher_feedback, ''), '\n', ?))
            WHERE assessment_id = ? AND student_user_id = ?
        ")->execute([$note, $assessmentId, $studentId]);
    }
    $aRow = AcademicAssessment::find($assessmentId);
    $isCourseQuiz = !empty($aRow['course_id']);
    if (!empty($res['is_late'])) {
        Session::flash('error', 'Your assessment was submitted after the allotted duration expired and has been flagged as Late.');
    } elseif ($isCourseQuiz) {
        Session::flash('success', '✅ Answers saved! Results and leaderboard will be published tomorrow.');
    } elseif ($res['is_evaluated']) {
        Session::flash('success', "Assessment submitted and evaluated! Your score: {$res['score']}");
    } else {
        Session::flash('success', 'Assessment submitted successfully! Teacher will grade your descriptive answers and handwritten working.');
    }
} catch (\Throwable $e) {
    error_log('Assessment submit error: ' . $e->getMessage());
    Session::flash('error', $e->getMessage());
}

Helper::redirect('/student/assessment/take?id=' . $assessmentId);
