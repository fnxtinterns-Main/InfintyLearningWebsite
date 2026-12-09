<?php
declare(strict_types=1);

require_once __DIR__ . '/../../infinitylearning/bootstrap.php';

use App\Auth;
use App\AcademicAssessment;
use App\MathAI;
use App\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    $teacher = Auth::requireTeacher();
} catch (\Throwable $e) {
    echo json_encode(['success' => false, 'error' => 'Authentication required: Teacher portal session expired.']);
    exit;
}

$action = trim((string)($_POST['action'] ?? $_GET['action'] ?? 'evaluate_submission'));
$assessmentId = (int)($_POST['assessment_id'] ?? $_GET['assessment_id'] ?? 0);
$submissionId = (int)($_POST['submission_id'] ?? $_GET['submission_id'] ?? 0);

if (in_array($action, ['apply_math_ai_grade', 'batch_grade_all', 'generate_questions'], true)) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !\App\Session::verifyCsrf($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid request or security token.']);
        exit;
    }
}

$db = Database::connect();

// Actions that do NOT require an existing assessment (e.g. creating/generating new questions)
if ($action === 'generate_questions') {
    $topic = trim((string)($_POST['topic'] ?? 'Algebra and Linear Equations'));
    $grade = trim((string)($_POST['grade'] ?? '8'));
    $count = min(10, max(1, (int)($_POST['count'] ?? 5)));
    $diff = trim((string)($_POST['difficulty'] ?? 'medium'));
    $subjectId = (int)($_POST['subject_id'] ?? 1);
    $autoSave = !empty($_POST['auto_save']);

    $questions = MathAI::generateAssessmentQuestions($topic, $grade, $count, $diff);

    $savedQuestionIds = [];
    if ($autoSave) {
        $teacherId = (int)Auth::id();
        $schoolId = !empty($teacher['school_id']) ? (int)$teacher['school_id'] : null;

        foreach ($questions as $q) {
            $insertedId = \App\QuestionBank::create([
                'subject_id' => $subjectId,
                'class_level' => $grade,
                'question_text' => $q['question_text'],
                'question_type' => $q['question_type'],
                'options' => $q['options'] ?? [],
                'correct_answer' => $q['correct_answer'],
                'explanation' => $q['solution_steps'] ?? '',
                'marks' => (float)($q['marks'] ?? 1.0),
                'difficulty' => $diff
            ], $teacherId, $schoolId);
            $savedQuestionIds[] = $insertedId;
        }
    }

    echo json_encode([
        'success' => true,
        'questions' => $questions,
        'saved_ids' => $savedQuestionIds
    ]);
    exit;
}

// For all other actions (evaluate, batch grade, mastery analytics), assessment is required
$assessment = AcademicAssessment::find($assessmentId);
if (!$assessment) {
    echo json_encode(['success' => false, 'error' => 'Assessment not found.']);
    exit;
}

// Strict ownership / authorization check: only teacher who authored or admin
if ((int)($assessment['teacher_user_id'] ?? 0) !== (int)Auth::id() && !(Auth::isSuperAdmin() || Auth::isSchoolAdmin())) {
    echo json_encode(['success' => false, 'error' => 'Permission denied: You can only evaluate assessments assigned to your classes.']);
    exit;
}

if ($action === 'evaluate_submission') {
    $stmt = $db->prepare("SELECT * FROM assessment_submissions WHERE id = ? AND assessment_id = ? LIMIT 1");
    $stmt->execute([$submissionId, $assessmentId]);
    $submission = $stmt->fetch();

    if (!$submission) {
        echo json_encode(['success' => false, 'error' => 'Submission not found.']);
        exit;
    }

    $evaluation = MathAI::evaluateSubmission($assessment, $submission);
    echo json_encode([
        'success' => true,
        'evaluation' => $evaluation
    ]);
    exit;
}

if ($action === 'apply_math_ai_grade') {
    $stmt = $db->prepare("SELECT * FROM assessment_submissions WHERE id = ? AND assessment_id = ? LIMIT 1");
    $stmt->execute([$submissionId, $assessmentId]);
    $submission = $stmt->fetch();

    if (!$submission) {
        echo json_encode(['success' => false, 'error' => 'Submission not found.']);
        exit;
    }

    $evaluation = MathAI::evaluateSubmission($assessment, $submission);
    $finalScore = $evaluation['total_score'];
    $feedback = "🤖 Math.AI Evaluated: " . $evaluation['summary_feedback'];

    $updateStmt = $db->prepare("
        UPDATE assessment_submissions
        SET score_obtained = ?,
            teacher_feedback = ?,
            is_evaluated = 1,
            evaluated_by = ?,
            evaluated_at = NOW(),
            status = 'evaluated'
        WHERE id = ? AND assessment_id = ?
    ");
    $updateStmt->execute([$finalScore, $feedback, (int)Auth::id(), $submissionId, $assessmentId]);

    echo json_encode([
        'success' => true,
        'message' => "Math.AI graded submission successfully with score {$finalScore} / {$assessment['total_marks']}",
        'score' => $finalScore,
        'feedback' => $feedback
    ]);
    exit;
}

if ($action === 'batch_grade_all') {
    $submissions = AcademicAssessment::getSubmissions($assessmentId);
    $gradedCount = 0;

    foreach ($submissions as $sub) {
        if (!empty($sub['is_evaluated'])) {
            continue; // Skip already graded
        }

        $evaluation = MathAI::evaluateSubmission($assessment, $sub);
        $finalScore = $evaluation['total_score'];
        $feedback = "🤖 Math.AI Evaluated: " . $evaluation['summary_feedback'];

        $updateStmt = $db->prepare("
            UPDATE assessment_submissions
            SET score_obtained = ?,
                teacher_feedback = ?,
                is_evaluated = 1,
                evaluated_by = ?,
                evaluated_at = NOW(),
                status = 'evaluated'
            WHERE id = ? AND assessment_id = ?
        ");
        $updateStmt->execute([$finalScore, $feedback, (int)Auth::id(), (int)$sub['id'], $assessmentId]);
        $gradedCount++;
    }

    echo json_encode([
        'success' => true,
        'message' => "Math.AI successfully batch-evaluated {$gradedCount} submissions!",
        'graded_count' => $gradedCount
    ]);
    exit;
}

if ($action === 'get_class_mastery') {
    $analytics = MathAI::computeClassMastery($assessmentId);
    echo json_encode([
        'success' => true,
        'analytics' => $analytics
    ]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Invalid action.']);
