<?php
declare(strict_types=1);

namespace App;

use PDO;

final class Razorpay
{
    private static bool $bootstrapped = false;

    public static function ensureTable(): void
    {
        if (self::$bootstrapped) return;
        try {
            $db = Database::connect();
            if (Database::guardNoDdlInTransaction($db, 'payment_transactions', 'Razorpay::ensureTable()')) {
                self::$bootstrapped = true;
                return;
            }
            $db->exec("
                CREATE TABLE IF NOT EXISTS `payment_transactions` (
                  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                  `user_id` bigint(20) UNSIGNED NOT NULL,
                  `fee_id` bigint(20) UNSIGNED DEFAULT NULL,
                  `course_id` bigint(20) UNSIGNED DEFAULT NULL,
                  `gateway` varchar(30) NOT NULL DEFAULT 'razorpay',
                  `order_id` varchar(100) NOT NULL,
                  `payment_id` varchar(100) DEFAULT NULL,
                  `signature` varchar(255) DEFAULT NULL,
                  `amount` decimal(10,2) NOT NULL,
                  `currency` varchar(10) NOT NULL DEFAULT 'INR',
                  `status` enum('created','authorized','captured','failed','refunded') NOT NULL DEFAULT 'created',
                  `receipt` varchar(100) DEFAULT NULL,
                  `notes` text DEFAULT NULL,
                  `raw_response` text DEFAULT NULL,
                  `created_at` datetime DEFAULT current_timestamp(),
                  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `uk_pt_order` (`order_id`),
                  KEY `idx_pt_payment` (`payment_id`),
                  KEY `idx_pt_user` (`user_id`),
                  KEY `idx_pt_fee` (`fee_id`),
                  KEY `idx_pt_course` (`course_id`),
                  KEY `idx_pt_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
            self::$bootstrapped = true;
        } catch (\Throwable $e) {
            // Ignore if connection not ready
        }
    }

    public static function getConfig(): array
    {
        $base = defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__);
        $cfg = [];
        if (file_exists($base . '/config/config.php')) {
            $all = require $base . '/config/config.php';
            $cfg = $all['razorpay'] ?? [];
        }

        return [
            'key_id'         => $cfg['key_id'] ?? Env::get('RAZORPAY_KEY_ID', ''),
            'key_secret'     => $cfg['key_secret'] ?? Env::get('RAZORPAY_KEY_SECRET', ''),
            'webhook_secret' => $cfg['webhook_secret'] ?? Env::get('RAZORPAY_WEBHOOK_SECRET', ''),
            'currency'       => $cfg['currency'] ?? Env::get('RAZORPAY_CURRENCY', 'INR'),
            'company_name'   => $cfg['company_name'] ?? Env::get('RAZORPAY_COMPANY_NAME', 'Infinity Learning'),
            'theme_color'    => $cfg['theme_color'] ?? Env::get('RAZORPAY_THEME_COLOR', '#F37021'),
        ];
    }

    public static function getKeyId(): string
    {
        $cfg = self::getConfig();
        return trim((string)($cfg['key_id'] ?? ''));
    }

    public static function getKeySecret(): string
    {
        $cfg = self::getConfig();
        return trim((string)($cfg['key_secret'] ?? ''));
    }

    public static function getWebhookSecret(): string
    {
        $cfg = self::getConfig();
        return trim((string)($cfg['webhook_secret'] ?? ''));
    }

    public static function isConfigured(): bool
    {
        return !empty(self::getKeyId()) && !empty(self::getKeySecret());
    }

    /**
     * Create an order with Razorpay Orders API.
     * Amount is passed in Rupees (e.g. 500.00) and converted to paise (50000).
     */
    public static function createOrder(float $amountInRupees, string $receipt, array $notes = [], int $userId = 0): array
    {
        if ($amountInRupees <= 0) {
            throw new \InvalidArgumentException("Payment amount must be greater than zero.");
        }

        self::ensureTable();
        $cfg = self::getConfig();
        $amountInPaise = (int)round($amountInRupees * 100);
        $keyId = self::getKeyId();
        $keySecret = self::getKeySecret();

        // If credentials are not yet set in .env, generate a test sandbox order
        if (empty($keyId) || empty($keySecret)) {
            $mockOrderId = 'order_demo_' . bin2hex(random_bytes(8));
            self::logOrder([
                'user_id'   => $userId,
                'fee_id'    => !empty($notes['fee_id']) ? (int)$notes['fee_id'] : null,
                'course_id' => !empty($notes['course_id']) ? (int)$notes['course_id'] : null,
                'order_id'  => $mockOrderId,
                'amount'    => $amountInRupees,
                'currency'  => $cfg['currency'],
                'status'    => 'created',
                'receipt'   => $receipt,
                'notes'     => json_encode($notes),
                'raw_response' => '{"mock": true, "note": "Razorpay API keys pending in .env"}'
            ]);

            return [
                'id'       => $mockOrderId,
                'entity'   => 'order',
                'amount'   => $amountInPaise,
                'currency' => $cfg['currency'],
                'receipt'  => $receipt,
                'status'   => 'created',
                'key_id'   => 'rzp_test_placeholder',
                'is_demo'  => true,
            ];
        }

        $payload = [
            'amount'   => $amountInPaise,
            'currency' => $cfg['currency'],
            'receipt'  => substr($receipt, 0, 40),
            'notes'    => array_map(fn($v) => (string)$v, $notes),
        ];

        $verifySsl = true;
        if (PHP_OS_FAMILY === 'Windows' && empty(ini_get('curl.cainfo')) && empty(ini_get('openssl.cafile'))) {
            $verifySsl = false;
        }

        $ch = curl_init('https://api.razorpay.com/v1/orders');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_USERPWD        => $keyId . ':' . $keySecret,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'User-Agent: InfinityLearning-Razorpay-Integration/1.0'
            ],
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
        ]);

        $response = @curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        if (PHP_VERSION_ID < 80000) curl_close($ch);

        if ($curlErr) {
            // Fallback only for non-production sandboxed/offline local test execution
            $appEnv = strtolower((string)($_ENV['APP_ENV'] ?? (getenv('APP_ENV') ?: Env::get('APP_ENV', 'local'))));
            if ($appEnv !== 'production' && (stripos($curlErr, 'SSL') !== false || stripos($curlErr, 'certificate') !== false || str_contains($curlErr, 'Could not resolve host') || str_contains($curlErr, 'Failed to connect'))) {
                $mockOrderId = 'order_offline_' . bin2hex(random_bytes(8));
                return [
                    'id'       => $mockOrderId,
                    'entity'   => 'order',
                    'amount'   => $amountInPaise,
                    'currency' => $cfg['currency'],
                    'receipt'  => $receipt,
                    'status'   => 'created',
                    'key_id'   => $keyId ?: 'rzp_test_placeholder',
                    'is_demo'  => true,
                ];
            }
            throw new \RuntimeException("Razorpay API connection error: " . $curlErr);
        }

        $data = json_decode((string)$response, true);
        if ($httpCode !== 200 || empty($data['id'])) {
            $errMsg = $data['error']['description'] ?? "HTTP $httpCode order creation failed";
            throw new \RuntimeException("Razorpay order generation failed: " . $errMsg);
        }

        self::logOrder([
            'user_id'   => $userId,
            'fee_id'    => !empty($notes['fee_id']) ? (int)$notes['fee_id'] : null,
            'course_id' => !empty($notes['course_id']) ? (int)$notes['course_id'] : null,
            'order_id'  => $data['id'],
            'amount'    => $amountInRupees,
            'currency'  => $data['currency'] ?? $cfg['currency'],
            'status'    => 'created',
            'receipt'   => $receipt,
            'notes'     => json_encode($notes),
            'raw_response' => (string)$response
        ]);

        $data['key_id'] = $keyId;
        $data['is_demo'] = false;
        return $data;
    }

    /**
     * Verify payment signature returned by Razorpay Checkout.
     * signature = HMAC_SHA256(order_id + '|' + payment_id, secret)
     */
    public static function verifyPaymentSignature(string $orderId, string $paymentId, string $signature): bool
    {
        $keySecret = self::getKeySecret();
        if (empty($keySecret)) {
            $cfg = require APP_ROOT . '/config/config.php';
            $isProd = (($cfg['app']['env'] ?? 'production') === 'production');
            if (!$isProd && (str_starts_with($orderId, 'order_demo_') || str_starts_with($paymentId, 'pay_demo_'))) {
                return true;
            }
            return false;
        }

        $expectedSignature = hash_hmac('sha256', $orderId . '|' . $paymentId, $keySecret);
        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Fetch payment info from Razorpay API.
     */
    public static function fetchPayment(string $paymentId): ?array
    {
        $keyId = self::getKeyId();
        $keySecret = self::getKeySecret();
        if (empty($keyId) || empty($keySecret) || str_starts_with($paymentId, 'pay_demo_')) {
            return [
                'id' => $paymentId,
                'status' => 'captured',
                'amount' => 10000,
                'currency' => 'INR',
                'method' => 'card',
            ];
        }

        $verifySsl = true;
        if (PHP_OS_FAMILY === 'Windows' && empty(ini_get('curl.cainfo')) && empty(ini_get('openssl.cafile'))) {
            $verifySsl = false;
        }

        $ch = curl_init('https://api.razorpay.com/v1/payments/' . urlencode($paymentId));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => $keyId . ':' . $keySecret,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
        ]);

        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) curl_close($ch);

        return ($code === 200 && $res) ? json_decode($res, true) : null;
    }

    /**
     * Process verified payment and record in student_fees / aiverse_enrollments.
     * Guaranteed idempotent and atomic with row-level locks.
     */
    public static function recordPaymentSuccess(string $orderId, string $paymentId, string $signature, array $meta = []): array
    {
        if (trim($orderId) === '' || trim($paymentId) === '') {
            throw new \InvalidArgumentException('Order ID and Payment ID are required.');
        }

        self::ensureTable();
        $db = Database::connect();
        FeeManagement::ensureTable();
        if (class_exists('\\App\\Aiverse')) {
            \App\Aiverse::ensureSchema();
        }
        if (class_exists('\\App\\AiqcCourseManager')) {
            \App\AiqcCourseManager::ensureSchema($db);
        }

        $result = null;
        $centralPurchaseId = 0;
        $maxAttempts = 4;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $centralPurchaseId = 0;
            $db->beginTransaction();
            try {
            // 1. Fetch transaction with row lock
            $stmt = $db->prepare("SELECT * FROM payment_transactions WHERE order_id = ? FOR UPDATE");
            $stmt->execute([$orderId]);
            $tx = $stmt->fetch();

            // Idempotent guard: if already captured, return immediately without re-crediting
            if ($tx && $tx['status'] === 'captured') {
                $db->commit();
                $existingReceipt = !empty($tx['receipt']) ? $tx['receipt'] : ('REC-RZP-' . strtoupper(substr($tx['payment_id'] ?: $paymentId, -8)));
                return [
                    'success'           => true,
                    'already_processed' => true,
                    'order_id'          => $orderId,
                    'payment_id'        => $tx['payment_id'] ?: $paymentId,
                    'receipt_number'    => $existingReceipt,
                    'amount'            => (float)$tx['amount'],
                    'status'            => 'captured'
                ];
            }

            // Prevent replay of the same payment_id across a different order_id
            $dupPay = $db->prepare("SELECT order_id FROM payment_transactions WHERE payment_id = ? AND status = 'captured' AND order_id != ? LIMIT 1 FOR UPDATE");
            $dupPay->execute([$paymentId, $orderId]);
            if ($dupPay->fetchColumn() !== false) {
                throw new \RuntimeException('Duplicate payment ID already recorded for another order.');
            }

            // Always prioritize trusted server-stored transaction values over untrusted client parameters
            $userId   = $tx && !empty($tx['user_id']) ? (int)$tx['user_id'] : (int)($meta['user_id'] ?? 0);
            $feeId    = $tx && !empty($tx['fee_id']) ? (int)$tx['fee_id'] : (!empty($meta['fee_id']) ? (int)$meta['fee_id'] : null);
            $courseId = $tx && !empty($tx['course_id']) ? (int)$tx['course_id'] : (!empty($meta['course_id']) ? (int)$meta['course_id'] : null);
            $amount   = $tx ? (float)$tx['amount'] : (float)($meta['amount'] ?? 0.0);

            if ($tx) {
                $expectedCurrency = strtoupper((string)($tx['currency'] ?? 'INR'));
                if (!empty($meta['currency']) && strtoupper((string)$meta['currency']) !== $expectedCurrency) {
                    throw new \RuntimeException('Payment currency mismatch.');
                }
                if (isset($meta['amount']) && (float)$meta['amount'] > 0 && abs((float)$meta['amount'] - (float)$tx['amount']) > 0.05) {
                    throw new \RuntimeException('Payment amount mismatch.');
                }
            }

            // 2. Update transaction status
            $cleanSig = substr($signature, 0, 255);
            $receiptNo = 'REC-RZP-' . strtoupper(substr($paymentId, -8));

            if ($tx) {
                $up = $db->prepare("
                    UPDATE payment_transactions
                    SET payment_id = ?, signature = ?, status = 'captured', receipt = ?, updated_at = NOW()
                    WHERE order_id = ?
                ");
                $up->execute([$paymentId, $cleanSig, $receiptNo, $orderId]);
            } else {
                // In case transaction was created directly via webhook before local table entry
                $ins = $db->prepare("
                    INSERT INTO payment_transactions
                    (user_id, fee_id, course_id, gateway, order_id, payment_id, signature, amount, currency, status, receipt)
                    VALUES (?, ?, ?, 'razorpay', ?, ?, ?, ?, 'INR', 'captured', ?)
                ");
                $ins->execute([$userId, $feeId, $courseId, $orderId, $paymentId, $cleanSig, $amount, $receiptNo]);
            }

            // 3. If fee_id attached, update student_fees record atomically
            if ($feeId > 0) {
                $fStmt = $db->prepare("SELECT * FROM student_fees WHERE id = ? FOR UPDATE");
                $fStmt->execute([$feeId]);
                $fee = $fStmt->fetch();

                if ($fee) {
                    $newPaid = (float)$fee['amount_paid'] + $amount;
                    $due     = (float)$fee['amount_due'];
                    $newStatus = ($newPaid >= $due) ? 'paid' : 'partial';

                    $fUp = $db->prepare("
                        UPDATE student_fees
                        SET amount_paid = ?,
                            status = ?,
                            payment_mode = 'card',
                            receipt_number = COALESCE(receipt_number, ?),
                            paid_at = NOW(),
                            notes = CONCAT(COALESCE(notes, ''), ' [Razorpay Txn: ', ?, ']')
                        WHERE id = ?
                    ");
                    $fUp->execute([$newPaid, $newStatus, $receiptNo, $paymentId, $feeId]);
                }
            }

            // 4. If course_id, bundle_id, or chapter_id attached, enroll student in Aiverse/mathAI
            $txNotes = !empty($tx['notes']) ? (json_decode((string)$tx['notes'], true) ?: []) : [];
            $bundleId = !empty($txNotes['bundle_id']) ? (int)$txNotes['bundle_id'] : (int)($meta['bundle_id'] ?? 0);
            $chapterId = !empty($txNotes['chapter_id']) ? (int)$txNotes['chapter_id'] : (int)($meta['chapter_id'] ?? 0);
            $centralPurchaseId = 0;
            if ($chapterId > 0 && $userId > 0) {
                if (class_exists('\\App\\Aiverse')) {
                    \App\Aiverse::enrollChapter($userId, $chapterId, $amount, $paymentId);
                }
            } elseif ($bundleId > 0 && $userId > 0) {
                if (class_exists('\\App\\Aiverse')) {
                    \App\Aiverse::enrollBundle($userId, $bundleId, 'razorpay');
                }
            } elseif ($courseId > 0 && $userId > 0) {
                // Lock root promo config BEFORE Aiverse::enrollStudent() touches aiverse_enrollments
                // so concurrent Razorpay captures and admin refunds never invert locks.
                if (class_exists('\\App\\AiqcCourseManager')) {
                    \App\AiqcCourseManager::getPricingConfig($db, true);
                }
                if (class_exists('\\App\\Aiverse')) {
                    $chosenSlot = !empty($meta['batch_slot'])
                        ? (string)$meta['batch_slot']
                        : (!empty($txNotes['batch_slot']) ? (string)$txNotes['batch_slot'] : null);
                    \App\Aiverse::enrollStudent($userId, $courseId, $amount, 'card', true, $chosenSlot, true);
                }
                if (class_exists('\\App\\AiqcCourseManager')) {
                    $cpMeta = ['receipt_number' => $receiptNo];
                    foreach (['original_price', 'discount', 'gst_rate', 'tax_amount', 'promo_tier'] as $mk) {
                        if (isset($txNotes[$mk])) {
                            $cpMeta[$mk] = $txNotes[$mk];
                        }
                    }
                    if (isset($txNotes['base_price'])) {
                        $cpMeta['amount'] = $txNotes['base_price'];
                    }
                    $cpRow = \App\AiqcCourseManager::recordWebsitePurchase($db, $userId, $courseId, $orderId, $paymentId, $amount, $cpMeta);
                    $centralPurchaseId = (int)($cpRow['id'] ?? 0);
                }
            }

            $db->commit();
            $result = [
                'success'        => true,
                'order_id'       => $orderId,
                'payment_id'     => $paymentId,
                'receipt_number' => $receiptNo,
                'amount'         => $amount,
                'status'         => 'captured'
            ];
            break;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $isDeadlock = $e instanceof \PDOException && (
                (string)$e->getCode() === '40001'
                || str_contains($e->getMessage(), '1213')
                || str_contains(strtolower($e->getMessage()), 'deadlock')
            );
            if (!$isDeadlock || $attempt >= $maxAttempts) {
                throw $e;
            }
            usleep(random_int(15000, 60000));
        }
        }

        if ($centralPurchaseId > 0 && class_exists('\\App\\PurchaseReceipt')) {
            try {
                \App\PurchaseReceipt::generatePdf($db, $centralPurchaseId);
                \App\PurchaseReceipt::sendEmailReceipt($db, $centralPurchaseId);
            } catch (\Throwable $e) {
                error_log('Razorpay central receipt error: ' . $e->getMessage());
            }
        }

        return $result ?? [
            'success'        => true,
            'order_id'       => $orderId,
            'payment_id'     => $paymentId,
            'receipt_number' => $receiptNo ?? '',
            'amount'         => $amount ?? 0.0,
            'status'         => 'captured'
        ];
    }

    private static function logOrder(array $d): void
    {
        try {
            $db = Database::connect();
            $stmt = $db->prepare("
                INSERT INTO payment_transactions
                (user_id, fee_id, course_id, gateway, order_id, amount, currency, status, receipt, notes, raw_response)
                VALUES (?, ?, ?, 'razorpay', ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    amount = VALUES(amount),
                    notes = VALUES(notes),
                    raw_response = VALUES(raw_response)
            ");
            $stmt->execute([
                (int)($d['user_id'] ?? 0),
                !empty($d['fee_id']) ? (int)$d['fee_id'] : null,
                !empty($d['course_id']) ? (int)$d['course_id'] : null,
                $d['order_id'],
                (float)($d['amount'] ?? 0.0),
                $d['currency'] ?? 'INR',
                $d['status'] ?? 'created',
                $d['receipt'] ?? null,
                $d['notes'] ?? null,
                $d['raw_response'] ?? null,
            ]);
        } catch (\Throwable $e) {}
    }
}
