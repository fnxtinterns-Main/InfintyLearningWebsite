<?php
declare(strict_types=1);

use App\Auth;
use App\Razorpay;
use App\Session;

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Please log in to complete payment.']);
    exit;
}

$user = Auth::user();
$userId = (int)$user['id'];

$raw = file_get_contents('php://input');
$data = json_decode($raw, true) ?: $_POST;
if (!Session::verifyCsrf($data['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid security token.']);
    exit;
}

$orderId   = trim((string)($data['razorpay_order_id'] ?? ''));
$paymentId = trim((string)($data['razorpay_payment_id'] ?? ''));
$signature = trim((string)($data['razorpay_signature'] ?? ''));
$feeId     = !empty($data['fee_id']) ? (int)$data['fee_id'] : 0;
$courseId  = !empty($data['course_id']) ? (int)$data['course_id'] : 0;
$bundleId  = !empty($data['bundle_id']) ? (int)$data['bundle_id'] : 0;
$chapterId = !empty($data['chapter_id']) ? (int)$data['chapter_id'] : 0;
$batchSlot = trim((string)($data['batch_slot'] ?? ''));
$amount    = !empty($data['amount']) ? (float)$data['amount'] : 0.0;

if (empty($orderId) || empty($paymentId)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing Razorpay order or payment transaction tokens.']);
    exit;
}

$txChk = \App\Database::connect()->prepare("SELECT user_id FROM payment_transactions WHERE order_id = ? LIMIT 1");
$txChk->execute([$orderId]);
$txOwner = $txChk->fetchColumn();
if ($txOwner !== false && (int)$txOwner !== $userId) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Order ownership mismatch.']);
    exit;
}

// 1. Verify Razorpay cryptographic signature
$isValid = Razorpay::verifyPaymentSignature($orderId, $paymentId, $signature);
if (!$isValid) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid Razorpay payment signature. Transaction rejected.']);
    exit;
}

// 2. Record payment in database
try {
    $result = Razorpay::recordPaymentSuccess($orderId, $paymentId, $signature, [
        'user_id'   => $userId,
        'fee_id'    => $feeId,
        'course_id' => $courseId,
        'bundle_id' => $bundleId,
        'chapter_id' => $chapterId,
        'batch_slot' => $batchSlot,
        'amount'    => $amount
    ]);

    $receiptNumber = $result['receipt_number'] ?? ('REC-RZP-' . substr($paymentId, -8));
    $finalAmount   = (float)($result['amount'] ?? $amount);
    $redirectUrl   = ($courseId > 0 || $bundleId > 0 || $chapterId > 0) ? '/dashboard' : '/student/fees';

    Session::flash('success', "Payment of ₹" . number_format($finalAmount, 2) . " successful via Razorpay! Receipt issued: " . $receiptNumber);

    echo json_encode([
        'success'        => true,
        'receipt_number' => $receiptNumber,
        'order_id'       => $orderId,
        'payment_id'     => $paymentId,
        'amount'         => $finalAmount,
        'redirect_url'   => $redirectUrl
    ]);
} catch (\Throwable $e) {
    error_log('Razorpay verify error for order ' . $orderId . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Payment verification encountered an error. Please contact support with your payment reference.']);
}
