<?php
declare(strict_types=1);

$appRoot = is_dir(__DIR__ . '/../../infinitylearning')
    ? __DIR__ . '/../../infinitylearning'
    : __DIR__ . '/../infinitylearning';

define('APP_ROOT', $appRoot);
require_once APP_ROOT . '/config/constants.php';
require_once APP_ROOT . '/src/autoload.php';

use App\{Session, Auth, FeeManagement, Helper};

Session::start();
Auth::requireRole('admin', 'teacher');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Helper::redirect('/school/fees');
}

if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Invalid token.');
    Helper::redirect('/school/fees');
}

$user = Auth::user();
if (($user['status'] ?? '') !== 'active') {
    http_response_code(403);
    exit('Account not active.');
}
$userId = (int)$user['id'];
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : 0;
$action = $_POST['action'] ?? 'assign';

try {
    if ($action === 'assign') {
        $payload = $_POST;
        if (!Auth::isSuperAdmin()) {
            $payload['school_id'] = $schoolId;
            $sid = (int)($payload['student_user_id'] ?? 0);
            $chk = \App\Database::connect()->prepare("SELECT 1 FROM users WHERE id = ? AND role = 'student' AND school_id = ? LIMIT 1");
            $chk->execute([$sid, $schoolId]);
            if (!$chk->fetch()) {
                throw new \RuntimeException('Student does not belong to your school.');
            }
        }
        FeeManagement::recordFee($payload, $userId);
        Session::flash('success', 'Fee due recorded successfully.');
    } elseif ($action === 'pay') {
        $feeId = (int)($_POST['fee_id'] ?? 0);
        $amountPaid = (float)($_POST['amount_paid'] ?? 0.0);
        $mode = $_POST['payment_mode'] ?? 'upi';
        $notes = $_POST['notes'] ?? '';
        if ($feeId <= 0 || $amountPaid <= 0) {
            throw new \RuntimeException('Invalid fee ID or payment amount.');
        }
        if (!Auth::isSuperAdmin()) {
            $chk = \App\Database::connect()->prepare("SELECT 1 FROM student_fees WHERE id = ? AND school_id = ? LIMIT 1");
            $chk->execute([$feeId, $schoolId]);
            if (!$chk->fetch()) {
                throw new \RuntimeException('Fee record not found in your school.');
            }
        }
        if (!FeeManagement::updatePayment($feeId, $amountPaid, $mode, $userId, $notes)) {
            throw new \RuntimeException('Fee record not found.');
        }
        Session::flash('success', 'Payment recorded and digital receipt issued.');
    }
} catch (\Throwable $e) {
    error_log('Fee save error: ' . $e->getMessage());
    Session::flash('error', 'Error: ' . $e->getMessage());
}

$redirect = (Auth::role() === 'teacher') ? '/teacher/fees' : '/school/fees';
Helper::redirect($redirect);
