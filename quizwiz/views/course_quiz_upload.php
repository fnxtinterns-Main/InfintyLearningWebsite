<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\QuizWiz;
use App\QuestionBank;
use App\AcademicAssessment;
use App\Session;

header('Content-Type: application/json');

if (!Auth::check() || !in_array(Auth::user()['role'] ?? '', ['admin', 'teacher'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$user = Auth::user();
$teacherId = (int)$user['id'];
$schoolId  = !empty($user['school_id']) ? (int)$user['school_id'] : null;

AcademicAssessment::ensureTable();
$db = Database::connect();

// GET: return existing folders & quizzes for a course (or redirect browser visits to /school/courses)
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $courseId = (int)($_GET['course_id'] ?? 0);
    if ($courseId <= 0 && !str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        \App\Helper::redirect('/school/courses');
    }
    if ($courseId <= 0) {
        echo json_encode(['success' => true, 'folders' => [], 'quizzes' => []]);
        exit;
    }
    $stmt = $db->prepare("
        SELECT id, title, folder_name, duration_minutes, per_question_seconds, total_marks, created_at
        FROM academic_assessments
        WHERE course_id = ?
        ORDER BY COALESCE(folder_name, 'General') ASC, id DESC
    ");
    $stmt->execute([$courseId]);
    $quizzes = $stmt->fetchAll();
    $folders = array_values(array_unique(array_filter(array_column($quizzes, 'folder_name'))));
    echo json_encode(['success' => true, 'folders' => $folders, 'quizzes' => $quizzes]);
    exit;
}

// POST: multi-file Nov 6th upload into a course folder
if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid security token. Please refresh.']);
    exit;
}

$courseId     = (int)($_POST['course_id'] ?? 0);
$folderName   = trim((string)($_POST['folder_name'] ?? 'General')) ?: 'General';
$classLevel   = trim((string)($_POST['class_level'] ?? 'Universal')) ?: 'Universal';
$durationMin  = max(0, (int)($_POST['duration_minutes'] ?? 30));
$perQSec      = max(0, (int)($_POST['per_question_seconds'] ?? 0));
$subjectId    = max(1, (int)($_POST['subject_id'] ?? 1));

if ($courseId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing course ID.']);
    exit;
}

$files = $_FILES['quiz_files'] ?? null;
if (!$files || empty($files['name'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Please select one or more .docx or .csv files.']);
    exit;
}

if (!is_array($files['name'])) {
    $files = [
        'name'     => [$files['name']],
        'tmp_name' => [$files['tmp_name']],
        'error'    => [$files['error']],
        'size'     => [$files['size']],
    ];
}

$createdQuizzes = [];
$totalQuestions = 0;

try {
    foreach ($files['name'] as $i => $origName) {
        $tmp = $files['tmp_name'][$i] ?? '';
        $err = $files['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_OK || !$tmp || !is_uploaded_file($tmp)) continue;

        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if ($ext === 'docx') {
            $parsed = QuizWiz::parseDocx($tmp);
        } elseif ($ext === 'csv') {
            $parsed = QuizWiz::parseCsv($tmp);
        } else {
            continue;
        }

        if (empty($parsed)) continue;

        $quizQuestions = [];
        $totalMarks = 0.0;
        foreach ($parsed as $q) {
            $marks = (float)($q['marks'] ?? 1.0);
            $totalMarks += $marks;
            $qId = QuestionBank::create([
                'subject_id'     => $subjectId,
                'class_level'    => $classLevel,
                'question_text'  => $q['question_text'],
                'question_type'  => $q['question_type'] ?? 'mcq',
                'options'        => $q['options'] ?? [],
                'image_url'      => $q['image_url'] ?? null,
                'correct_answer' => $q['correct_answer'] ?? '',
                'explanation'    => $q['explanation'] ?? '',
                'marks'          => $marks,
                'negative_marks' => (float)($q['negative_marks'] ?? 0.0),
                'difficulty'     => 'medium',
            ], $teacherId, $schoolId);

            $quizQuestions[] = [
                'id'             => $qId,
                'question_text'  => $q['question_text'],
                'question_type'  => $q['question_type'] ?? 'mcq',
                'options_json'   => json_encode($q['options'] ?? []),
                'image_url'      => $q['image_url'] ?? null,
                'correct_answer' => $q['correct_answer'] ?? '',
                'explanation'    => $q['explanation'] ?? '',
                'marks'          => $marks,
                'negative_marks' => (float)($q['negative_marks'] ?? 0.0),
                'difficulty'     => 'medium',
            ];
            $totalQuestions++;
        }

        $quizTitle = trim((string)pathinfo($origName, PATHINFO_FILENAME));
        $quizTitle = str_replace(['_', '-'], ' ', $quizTitle) ?: ('Quiz ' . date('d M H:i'));

        $aId = AcademicAssessment::create([
            'course_id'            => $courseId,
            'folder_name'          => $folderName,
            'subject_id'           => $subjectId,
            'class_level'          => $classLevel,
            'title'                => $quizTitle,
            'assessment_type'      => 'quizwiz',
            'total_marks'          => $totalMarks,
            'passing_marks'        => round($totalMarks * 0.4, 1),
            'duration_minutes'     => $durationMin,
            'per_question_seconds' => $perQSec,
            'questions'            => $quizQuestions,
            'status'               => 'published',
        ], $teacherId, $schoolId);

        $createdQuizzes[] = ['id' => $aId, 'title' => $quizTitle, 'questions' => count($quizQuestions)];
    }

    if (empty($createdQuizzes)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No valid Nov 6th format questions found in the uploaded file(s).']);
        exit;
    }

    echo json_encode([
        'success'         => true,
        'folder'          => $folderName,
        'quizzes_created' => count($createdQuizzes),
        'total_questions' => $totalQuestions,
        'quizzes'         => $createdQuizzes,
    ]);
} catch (\Throwable $e) {
    error_log('course_quiz_upload error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not process the uploaded quiz file. Please check the template format and try again.']);
}
