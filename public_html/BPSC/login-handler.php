<?php
if (!defined('BPSC_ROOT')) define('BPSC_ROOT', is_dir(dirname(__DIR__, 2) . '/bpsc') ? dirname(__DIR__, 2) . '/bpsc' : __DIR__);
/**
 * Infinity Learning - Login Action Handler Endpoint
 * Authenticates registered users against local repository
 */

define('BPSC_PORTAL', true);

require_once BPSC_ROOT . '/config/config.php';
require_once BPSC_ROOT . '/config/constants.php';
require_once BPSC_ROOT . '/config/database.php';
require_once BPSC_ROOT . '/src/Auth.php';

$isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) 
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
    || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')
    || isset($_POST['ajax']);

// Also support JSON payloads
if (empty($_POST)) {
    $rawInput = file_get_contents('php://input');
    if (!empty($rawInput)) {
        $jsonData = json_decode($rawInput, true);
        if (is_array($jsonData)) {
            $_POST = $jsonData;
            $isAjax = true;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'message' => 'Method not allowed. Use POST.'
        ]);
    } else {
        header('Location: index.php');
    }
    exit;
}

$identifier = trim($_POST['identifier'] ?? $_POST['email'] ?? $_POST['username'] ?? '');
$password   = $_POST['password'] ?? '';
$role       = trim($_POST['role'] ?? ROLE_STUDENT);
$rememberMe = !isset($_POST['remember_me']) ? true : !in_array($_POST['remember_me'], ['0', 'false', false, 0, ''], true);

if (empty($identifier) || empty($password)) {
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'message' => 'Please provide both your registered email/phone and password.'
        ]);
    } else {
        header('Location: index.php?error=' . urlencode('Please provide both your registered email/phone and password.'));
    }
    exit;
}

// Perform authentication attempt
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$rlFile = sys_get_temp_dir() . '/bpsc_rl_' . hash('sha256', $ip) . '.json';
$now = time();
$rl = is_file($rlFile) ? (json_decode((string)@file_get_contents($rlFile), true) ?: []) : [];
$rl = array_values(array_filter($rl, fn($ts) => is_int($ts) && $ts > ($now - 900)));
if (count($rl) >= 10) {
    $msg = 'Too many login attempts. Please wait 15 minutes and try again.';
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => $msg]);
    } else {
        header('Location: index.php?error=' . urlencode($msg));
    }
    exit;
}

$result = Auth::attempt($identifier, $password, $role, $rememberMe);
if ($result['success']) {
    @unlink($rlFile);
} else {
    $rl[] = $now;
    @file_put_contents($rlFile, json_encode($rl), LOCK_EX);
}

if (!$isAjax) {
    if ($result['success']) {
        header('Location: index.php');
    } else {
        header('Location: index.php?error=' . urlencode($result['message']));
    }
    exit;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($result);
exit;
