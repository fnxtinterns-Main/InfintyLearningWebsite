<?php
declare(strict_types=1);

use App\Auth;
use App\Database;
use App\FeeManagement;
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
    echo json_encode(['success' => false, 'error' => 'Please log in to initiate payment.']);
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

$feeId = !empty($data['fee_id']) ? (int)$data['fee_id'] : 0;
$courseId = !empty($data['course_id']) ? (int)$data['course_id'] : 0;
$bundleId = !empty($data['bundle_id']) ? (int)$data['bundle_id'] : 0;
$chapterId = !empty($data['chapter_id']) ? (int)$data['chapter_id'] : 0;
$customAmount = !empty($data['amount']) ? (float)$data['amount'] : 0.0;

$amountToPay = 0.0;
$description = 'Infinity Learning Payment';
$receiptTag = 'rcpt_' . $userId . '_' . time();

$db = Database::connect();

if ($feeId > 0) {
    FeeManagement::ensureTable();
    $stmt = $db->prepare("SELECT * FROM student_fees WHERE id = ? LIMIT 1");
    $stmt->execute([$feeId]);
    $fee = $stmt->fetch();

    if (!$fee) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Fee invoice not found.']);
        exit;
    }

    // Authorization check: student can only pay their own fee, school admins only their school's fees
    if ($user['role'] === 'student' && (int)$fee['student_user_id'] !== $userId) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Unauthorized fee invoice access.']);
        exit;
    }
    if ($user['role'] === 'teacher' || (Auth::isSchoolAdmin() && (int)($fee['school_id'] ?? 0) !== (int)$user['school_id'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Unauthorized fee invoice access.']);
        exit;
    }

    $pending = max(0.0, (float)$fee['amount_due'] - (float)($fee['discount'] ?? 0) - (float)$fee['amount_paid']);
    $amountToPay = ($customAmount > 0 && $customAmount <= $pending) ? $customAmount : $pending;
    $description = 'Fee: ' . ($fee['notes'] ?: ($fee['fee_month'] . ' ' . $fee['fee_type']));
    $receiptTag = 'fee_' . $feeId . '_' . time();
} elseif ($courseId > 0) {
    $stmt = $db->prepare("SELECT * FROM aiverse_courses WHERE id = ? LIMIT 1");
    $stmt->execute([$courseId]);
    $course = $stmt->fetch();

    if (!$course) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Course program not found.']);
        exit;
    }
    if (($course['status'] ?? '') !== 'published') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'This course is currently deactivated and cannot be purchased.']);
        exit;
    }
    $quote = null;
    $promoAllocId = 0;
    if (class_exists('\\App\\AiqcCourseManager')) {
        $quote = \App\AiqcCourseManager::quoteCourseCheckout($db, $userId, $courseId);
        if (empty($quote['allowed'])) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => (string)($quote['reason'] ?? 'Not eligible to purchase this course.')]);
            exit;
        }
    }

    $chosenSlot = trim((string)($data['batch_slot'] ?? ''));
    if ($chosenSlot !== '') {
        if (!in_array($chosenSlot, \App\Aiverse::TIME_SLOTS, true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid time slot selected.']);
            exit;
        }
        $slotCounts = \App\Aiverse::slotCountsForCourse($courseId);
        if (($slotCounts[$chosenSlot] ?? 0) >= 50) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => 'Selected time slot (' . $chosenSlot . ') is now full. Please pick another slot.']);
            exit;
        }
    }

    if ($quote !== null) {
        if (($quote['course_kind'] ?? '') === 'aiqc_annual') {
            $tempRef = 'tmp_' . bin2hex(random_bytes(8));
            $quote = \App\AiqcCourseManager::reserveAnnualCheckoutQuote($db, $userId, $courseId, $tempRef);
            $promoAllocId = (int)($quote['allocation_id'] ?? 0);
        }
        $amountToPay = (float)$quote['final_inr'];
    } else {
        $amountToPay = \App\Aiverse::effectiveFee($course);
    }
    $description = 'Course: ' . $course['title'];
    $receiptTag = 'crs_' . $courseId . '_' . time();
} elseif ($bundleId > 0) {
    $stmt = $db->prepare("SELECT * FROM aiverse_bundles WHERE id = ? LIMIT 1");
    $stmt->execute([$bundleId]);
    $bundle = $stmt->fetch();

    if (!$bundle) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Course bundle not found.']);
        exit;
    }

    $amountToPay = (float)($bundle['bundle_price'] ?? 0.0);
    $description = 'Bundle: ' . $bundle['title'];
    $receiptTag = 'bnd_' . $bundleId . '_' . time();
} elseif ($chapterId > 0) {
    \App\Aiverse::ensureSchema();
    $stmt = $db->prepare("SELECT * FROM course_chapters WHERE id = ? LIMIT 1");
    $stmt->execute([$chapterId]);
    $chapter = $stmt->fetch();

    if (!$chapter) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Chapter ticket not found.']);
        exit;
    }

    $amountToPay = (float)($chapter['ticket_price'] ?? 0.0);
    $description = 'Chapter Ticket: ' . $chapter['title'];
    $receiptTag = 'ch_' . $chapterId . '_' . time();
} elseif ($customAmount > 0) {
    $amountToPay = $customAmount;
    $description = trim($data['description'] ?? 'Portal Tuition Payment');
    $receiptTag = 'gen_' . $userId . '_' . time();
}

if ($amountToPay <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No outstanding balance or valid payment amount specified.']);
    exit;
}

try {
    $notes = [
        'user_id' => (string)$userId,
        'user_email' => (string)($user['email'] ?? ''),
        'fee_id' => (string)$feeId,
        'course_id' => (string)$courseId,
        'bundle_id' => (string)$bundleId,
        'chapter_id' => (string)$chapterId,
        'batch_slot' => $chosenSlot,
        'description' => substr($description, 0, 100),
    ];
    if (!empty($quote)) {
        $notes['original_price'] = number_format(((int)$quote['original_paise']) / 100, 2, '.', '');
        $notes['base_price']     = number_format(((int)$quote['base_paise']) / 100, 2, '.', '');
        $notes['discount']       = number_format(((int)$quote['discount_paise']) / 100, 2, '.', '');
        $notes['gst_rate']       = number_format((float)$quote['gst_rate'], 2, '.', '');
        $notes['tax_amount']     = number_format(((int)$quote['tax_paise']) / 100, 2, '.', '');
        if (!empty($quote['promo_tier'])) {
            $notes['promo_tier'] = (string)$quote['promo_tier'];
        }
    }

    $order = Razorpay::createOrder($amountToPay, $receiptTag, $notes, $userId);
    if (!empty($promoAllocId) && !empty($order['id']) && class_exists('\\App\\AiqcCourseManager')) {
        \App\AiqcCourseManager::bindPromoOrderRef($db, $promoAllocId, (string)$order['id']);
    }
    $cfg = Razorpay::getConfig();

    echo json_encode([
        'success'      => true,
        'order_id'     => $order['id'],
        'amount'       => $order['amount'], // in paise
        'amount_inr'   => $amountToPay,
        'currency'     => $order['currency'] ?? 'INR',
        'key_id'       => $order['key_id'] ?? $cfg['key_id'],
        'company_name' => $cfg['company_name'],
        'theme_color'  => $cfg['theme_color'],
        'description'  => $description,
        'is_demo'      => !empty($order['is_demo']),
        'prefill'      => [
            'name'    => $user['name'] ?? ($user['email'] ?? 'Student'),
            'email'   => $user['email'] ?? '',
            'contact' => $user['phone'] ?? '',
        ]
    ]);
} catch (\Throwable $e) {
    if (!empty($promoAllocId) && class_exists('\\App\\AiqcCourseManager')) {
        try {
            \App\AiqcCourseManager::releasePromoReservation($db, (int)$promoAllocId);
        } catch (\Throwable $ignored) {}
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
