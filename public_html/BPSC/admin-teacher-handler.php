<?php
/**
 * Infinity Learning - Admin Teacher Management Action Endpoint
 * Approves, Declines, or Removes Teachers
 */

define('BPSC_PORTAL', true);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/src/UserManager.php';
require_once __DIR__ . '/src/Auth.php';

header('Content-Type: application/json; charset=utf-8');

$currentUser = Auth::user();
if (!Auth::check() || !in_array($currentUser['role'] ?? '', ['admin', 'super_admin'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized: Administrator access required.']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = trim($method === 'POST' ? ($_POST['action'] ?? '') : ($_GET['action'] ?? 'list'));
if ($method !== 'POST' && $action !== 'list') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
    exit;
}
$teacherId = trim($_POST['teacher_id'] ?? '');

switch ($action) {
    case 'approve':
        if (empty($teacherId)) {
            echo json_encode(['success' => false, 'message' => 'Missing teacher ID.']);
            exit;
        }
        $res = UserManager::approveTeacher($teacherId);
        $res['pending'] = UserManager::getPendingTeachers();
        $res['approved'] = UserManager::getApprovedTeachers();
        echo json_encode($res);
        exit;

    case 'decline':
        if (empty($teacherId)) {
            echo json_encode(['success' => false, 'message' => 'Missing teacher ID.']);
            exit;
        }
        $res = UserManager::declineTeacher($teacherId);
        $res['pending'] = UserManager::getPendingTeachers();
        $res['approved'] = UserManager::getApprovedTeachers();
        echo json_encode($res);
        exit;

    case 'remove':
        if (empty($teacherId)) {
            echo json_encode(['success' => false, 'message' => 'Missing teacher ID.']);
            exit;
        }
        $res = UserManager::removeTeacher($teacherId);
        $res['pending'] = UserManager::getPendingTeachers();
        $res['approved'] = UserManager::getApprovedTeachers();
        echo json_encode($res);
        exit;

    case 'list':
    default:
        echo json_encode([
            'success' => true,
            'pending' => UserManager::getPendingTeachers(),
            'approved' => UserManager::getApprovedTeachers()
        ]);
        exit;
}

