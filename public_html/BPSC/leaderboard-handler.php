<?php
if (!defined('BPSC_ROOT')) define('BPSC_ROOT', is_dir(dirname(__DIR__, 2) . '/bpsc') ? dirname(__DIR__, 2) . '/bpsc' : __DIR__);
/**
 * Infinity Learning - BPSC TRE 4.0 Leaderboard API Handler
 * Handles real-time candidate merit ranking by District and State
 */

define('BPSC_PORTAL', true);

require_once BPSC_ROOT . '/config/config.php';
require_once BPSC_ROOT . '/config/constants.php';
require_once BPSC_ROOT . '/src/Auth.php';
require_once BPSC_ROOT . '/src/UserManager.php';
require_once BPSC_ROOT . '/src/LeaderboardManager.php';

header('Content-Type: application/json; charset=utf-8');

$currentUser = Auth::user();
$currentUserId = $currentUser['id'] ?? null;
$currentUserDistrict = !empty($currentUser['district']) ? $currentUser['district'] : 'all';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'record_test') {
        if (!Auth::verifyCsrf()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Invalid security token. Please refresh.']);
            exit;
        }
        if (!Auth::rateLimitHit('leaderboard_record', 30, 3600)) {
            http_response_code(429);
            echo json_encode(['success' => false, 'message' => 'Too many submissions. Please wait before submitting again.']);
            exit;
        }
        if (!$currentUserId) {
            echo json_encode([
                'success' => false,
                'message' => 'Candidate must be logged in to record assessment scores.'
            ]);
            exit;
        }

        $paperId = trim($_POST['paper_id'] ?? '');
        $answersRaw = $_POST['answers'] ?? '';
        $answers = is_string($answersRaw) ? json_decode($answersRaw, true) : (is_array($answersRaw) ? $answersRaw : null);

        if ($paperId === '' || !is_array($answers)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Valid paper_id and answers are required.']);
            exit;
        }

        // Grade strictly on the server from the stored question paper
        $paper = Database::fetchOne("SELECT id, title, questions, total_marks, penalty FROM question_papers WHERE id = :id LIMIT 1", [':id' => $paperId]);
        if (!$paper) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Question paper not found.']);
            exit;
        }

        $questions = !empty($paper['questions']) && is_string($paper['questions'])
            ? (json_decode($paper['questions'], true) ?: [])
            : [];
        $defaultPenalty = abs((float)($paper['penalty'] ?? 0.33));
        $netScore = 0.0;
        $computedTotal = 0.0;

        foreach ($questions as $q) {
            $qId = (string)($q['id'] ?? '');
            $posMarks = (float)($q['posMarks'] ?? $q['marks'] ?? 1.0);
            $negMarks = isset($q['negMarks']) ? abs((float)$q['negMarks']) : (isset($q['penalty']) ? abs((float)$q['penalty']) : $defaultPenalty);
            $computedTotal += $posMarks;

            if ($qId === '' || !array_key_exists($qId, $answers) || $answers[$qId] === null || $answers[$qId] === '') {
                continue;
            }
            $userChoice = (int)$answers[$qId];
            $correctIdx = -1;
            foreach (($q['options'] ?? []) as $oIdx => $opt) {
                if (is_array($opt) && (!empty($opt['isCorrect']) || !empty($opt['correct']) || !empty($opt['is_correct']))) {
                    $correctIdx = (int)$oIdx;
                    break;
                }
            }
            if ($correctIdx === -1) {
                $correctIdx = (int)($q['ans'] ?? $q['correctAnswer'] ?? 0);
            }
            if ($userChoice === $correctIdx) {
                $netScore += $posMarks;
            } else {
                $netScore -= $negMarks;
            }
        }

        $totalMarks = $computedTotal > 0 ? $computedTotal : max(1.0, (float)($paper['total_marks'] ?? 150.0));
        $score = round(max(0.0, min($totalMarks, $netScore)), 2);
        $accuracy = $totalMarks > 0 ? round(($score / $totalMarks) * 100, 1) : 0.0;
        $paperTitle = (string)($paper['title'] ?? 'BPSC CBT Assessment');

        $res = LeaderboardManager::recordTest($currentUserId, $paperId, $paperTitle, $score, $totalMarks, $accuracy);

        // Fetch updated rankings
        $leaderboard = LeaderboardManager::getLeaderboard('district', $currentUserDistrict, $currentUserId);
        $res['leaderboard'] = $leaderboard;

        echo json_encode($res);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Unsupported POST action']);
    exit;
}

// GET Handler
if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Authentication required.']);
    exit;
}
$scope = trim($_GET['scope'] ?? 'district');
$district = trim($_GET['district'] ?? $currentUserDistrict);

if (empty($district) || $district === 'null') {
    $district = $currentUserDistrict;
}

$data = LeaderboardManager::getLeaderboard($scope, $district, $currentUserId);

echo json_encode([
    'success' => true,
    'data' => $data
]);
exit;
