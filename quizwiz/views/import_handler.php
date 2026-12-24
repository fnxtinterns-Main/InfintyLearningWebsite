<?php
declare(strict_types=1);

use App\Auth;
use App\QuizWiz;
use App\Session;

header('Content-Type: application/json');

if (!Auth::check() || !in_array(Auth::user()['role'] ?? '', ['teacher', 'admin', 'superadmin'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized. Teacher or Admin access required.']);
    exit;
}

$user = Auth::user();
$teacherId = (int)$user['id'];
$schoolId  = !empty($user['school_id']) ? (int)$user['school_id'] : null;

$subjectId  = !empty($_POST['subject_id']) ? (int)$_POST['subject_id'] : 1;
$classLevel = trim((string)($_POST['class_level'] ?? 'Class 8'));
$tableText  = trim((string)($_POST['table_text'] ?? ''));
$buildPaper = !empty($_POST['build_paper']) && $_POST['build_paper'] !== '0';
$paperTitle = !empty($_POST['paper_title']) ? trim((string)$_POST['paper_title']) : null;

$parsedQuestions = [];

try {
    if (!empty($_FILES['quizwiz_file']['tmp_name']) && is_uploaded_file($_FILES['quizwiz_file']['tmp_name'])) {
        $file = $_FILES['quizwiz_file'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext === 'docx') {
            $parsedQuestions = QuizWiz::parseDocx($file['tmp_name']);
        } elseif ($ext === 'csv') {
            $parsedQuestions = QuizWiz::parseCsv($file['tmp_name']);
        } else {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Please upload a valid Word document (.docx) or spreadsheet (.csv).']);
            exit;
        }
    } elseif (!empty($tableText)) {
        $parsedQuestions = QuizWiz::parseText($tableText);
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Please upload a .docx/.csv file or paste Quiz-Wiz tabular text.']);
        exit;
    }

    if (empty($parsedQuestions)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No valid Nov 6th Quiz-Wiz formatted questions detected in the input.']);
        exit;
    }

    $res = QuizWiz::importQuestions(
        $parsedQuestions,
        $teacherId,
        $schoolId,
        $subjectId,
        $classLevel,
        $buildPaper,
        $paperTitle
    );

    $msg = "Successfully imported {$res['imported']} question(s) in Nov 6th format into your Question Bank.";
    if (!empty($res['assessment_id'])) {
        $msg .= " Question Paper automatically generated!";
    }
    Session::flash('success', $msg);

    $paperUrl = !empty($res['assessment_id']) ? "/teacher/question-paper?id=" . (int)$res['assessment_id'] : null;

    echo json_encode([
        'success'             => true,
        'imported'            => $res['imported'],
        'ids'                 => $res['ids'],
        'assessment_id'       => $res['assessment_id'],
        'question_paper_url'  => $paperUrl,
        'message'             => $msg
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Quiz-Wiz import failed: ' . $e->getMessage()]);
}
