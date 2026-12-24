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
        if (!$currentUserId) {
            echo json_encode([
                'success' => false,
                'message' => 'Candidate must be logged in to record assessment scores.'
            ]);
            exit;
        }

        $paperId = trim($_POST['paper_id'] ?? 'QP_TEST');
        $paperTitle = trim($_POST['paper_title'] ?? 'BPSC CBT Assessment');
        $totalMarks = max(1.0, min(150.0, (float)($_POST['total_marks'] ?? 150.0)));
        $score = max(0.0, min($totalMarks, (float)($_POST['score'] ?? 0.0)));
        $accuracy = max(0.0, min(100.0, (float)($_POST['accuracy'] ?? round(($score / $totalMarks) * 100, 1))));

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

