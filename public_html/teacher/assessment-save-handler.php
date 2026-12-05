<?php
declare(strict_types=1);

$appRoot = is_dir(__DIR__ . '/../../infinitylearning')
    ? __DIR__ . '/../../infinitylearning'
    : __DIR__ . '/../infinitylearning';

define('APP_ROOT', $appRoot);
require_once APP_ROOT . '/config/constants.php';
require_once APP_ROOT . '/src/autoload.php';

use App\{Session, Auth, AcademicAssessment, QuestionBank, Helper};

Session::start();
Auth::requireRole('teacher', 'admin');

$user = Auth::user();
$isAdmin = ($user['role'] ?? '') === 'admin';
$backUrl = $isAdmin ? '/school/assessments' : '/teacher/assessments';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Helper::redirect($backUrl);
}

if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Invalid request token.');
    Helper::redirect($backUrl);
}

$teacherId = (int)$user['id'];
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : null;

// Handle Delete
if (($_POST['action'] ?? '') === 'delete') {
    $delId = (int)($_POST['assessment_id'] ?? 0);
    if ($delId > 0 && AcademicAssessment::delete($delId, $teacherId, $schoolId)) {
        Session::flash('success', 'Assessment deleted successfully.');
    } else {
        Session::flash('error', 'Could not delete assessment.');
    }
    Helper::redirect($backUrl);
}

$assessmentId = (int)($_POST['assessment_id'] ?? 0);
$questionIds = array_map('intval', $_POST['question_ids'] ?? []);
if (empty($questionIds)) {
    Session::flash('error', 'Please select at least 1 question for the assessment.');
    Helper::redirect(($isAdmin ? '/school/assessment/new' : '/teacher/assessment/new') . ($assessmentId ? '?edit=' . $assessmentId : ''));
}

$questionsList = [];
foreach ($questionIds as $qid) {
    $q = QuestionBank::find($qid);
    if ($q) {
        $questionsList[] = $q;
    }
}

$_POST['questions'] = $questionsList;

try {
    if ($assessmentId > 0 && ($_POST['action'] ?? '') === 'update') {
        AcademicAssessment::update($assessmentId, $_POST, $teacherId, $schoolId);
        Session::flash('success', 'Assessment updated successfully!');
    } else {
        $id = AcademicAssessment::create($_POST, $teacherId, $schoolId);
        Session::flash('success', 'Assessment published successfully!');
    }
    Helper::redirect($backUrl);
} catch (\Throwable $e) {
    error_log('Assessment save failed: ' . $e->getMessage());
    Session::flash('error', 'Failed to save assessment: ' . $e->getMessage());
    Helper::redirect(($isAdmin ? '/school/assessment/new' : '/teacher/assessment/new') . ($assessmentId ? '?edit=' . $assessmentId : ''));
}
