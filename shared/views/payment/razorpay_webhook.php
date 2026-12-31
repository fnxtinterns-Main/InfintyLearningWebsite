<?php
declare(strict_types=1);

use App\Razorpay;
use App\Env;

header('Content-Type: application/json');

// Only allow POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit;
}

$rawPayload = file_get_contents('php://input');
$signature  = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';

if (empty($rawPayload)) {
    http_response_code(400);
    echo json_encode(['error' => 'Empty payload']);
    exit;
}

$data = json_decode($rawPayload, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

$event = $data['event'] ?? '';
$webhookSecret = Razorpay::getWebhookSecret();

// 1. Verify webhook signature unconditionally
if (empty($webhookSecret) || empty($signature)) {
    http_response_code(403);
    echo json_encode(['error' => 'Missing webhook secret or signature']);
    exit;
}
$expected = hash_hmac('sha256', $rawPayload, $webhookSecret);
if (!hash_equals($expected, $signature)) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid webhook signature']);
    exit;
}

// 2. Handle payment events
if (in_array($event, ['payment.captured', 'order.paid'], true)) {
    $paymentEntity = $data['payload']['payment']['entity'] ?? [];
    $orderEntity   = $data['payload']['order']['entity'] ?? [];

    $orderId   = $paymentEntity['order_id'] ?? ($orderEntity['id'] ?? '');
    $paymentId = $paymentEntity['id'] ?? '';
    $notes     = $paymentEntity['notes'] ?? ($orderEntity['notes'] ?? []);

    if (!empty($orderId) && !empty($paymentId)) {
        try {
            Razorpay::recordPaymentSuccess(
                $orderId,
                $paymentId,
                $signature ?: 'webhook_verified',
                [
                    'user_id'   => !empty($notes['user_id']) ? (int)$notes['user_id'] : 0,
                    'fee_id'    => !empty($notes['fee_id']) ? (int)$notes['fee_id'] : null,
                    'course_id' => !empty($notes['course_id']) ? (int)$notes['course_id'] : null,
                    'bundle_id' => !empty($notes['bundle_id']) ? (int)$notes['bundle_id'] : null,
                    'chapter_id' => !empty($notes['chapter_id']) ? (int)$notes['chapter_id'] : null,
                    'amount'    => !empty($paymentEntity['amount']) ? ((float)$paymentEntity['amount'] / 100.0) : 0.0,
                    'currency'  => $paymentEntity['currency'] ?? ($orderEntity['currency'] ?? ''),
                ]
            );
        } catch (\Throwable $e) {
            error_log("Razorpay webhook error: " . $e->getMessage());
        }
    }
}

http_response_code(200);
echo json_encode(['status' => 'ok', 'event' => $event]);
