<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * Centralized AIQC 2027 Course Hierarchy, Purchase Restrictions (Website & Classplus),
 * Enrollment Mapping, and Official Championship Entitlement Integration.
 */
final class AiqcCourseManager
{
    public const PARENT_SLUG = 'all-india-quiz-championship-2027';
    public const PROMO_CACHE_KEY = 'aiqc_promo_status_v1';

    private static bool $schemaReady = false;

    public static function ensureSchema(PDO $db): void
    {
        if (self::$schemaReady) {
            return;
        }
        if (Database::guardNoDdlInTransaction($db, 'course_purchases', 'AiqcCourseManager::ensureSchema()')) {
            self::$schemaReady = true;
            return;
        }
        $sqlPath = dirname(__DIR__, 2) . '/shared/database/migrations/20261231_aiqc_courses_purchases_receipts.sql';
        if (is_file($sqlPath)) {
            $sql = (string)preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($sqlPath));
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
                if ($stmt !== '') {
                    $db->exec($stmt);
                }
            }
        }
        $sqlPath2 = dirname(__DIR__, 2) . '/shared/database/migrations/20261231_aiqc_pricing_banners.sql';
        if (is_file($sqlPath2)) {
            $sql2 = (string)preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($sqlPath2));
            foreach (array_filter(array_map('trim', explode(';', $sql2))) as $stmt) {
                if ($stmt !== '') {
                    $db->exec($stmt);
                }
            }
        }
        $cols = [
            'parent_course_id'     => "ALTER TABLE aiverse_courses ADD COLUMN parent_course_id INT(11) UNSIGNED NULL AFTER id, ADD INDEX idx_ac_parent (parent_course_id)",
            'course_kind'          => "ALTER TABLE aiverse_courses ADD COLUMN course_kind ENUM('regular','aiqc_annual','aiqc_monthly') NOT NULL DEFAULT 'regular' AFTER parent_course_id",
            'aiqc_month_number'    => "ALTER TABLE aiverse_courses ADD COLUMN aiqc_month_number TINYINT UNSIGNED NULL AFTER course_kind",
            'aiqc_upgrade_enabled' => "ALTER TABLE aiverse_courses ADD COLUMN aiqc_upgrade_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER aiqc_month_number",
            'banner_storage_path'  => "ALTER TABLE aiverse_courses ADD COLUMN banner_storage_path VARCHAR(255) NULL AFTER aiqc_upgrade_enabled",
        ];
        foreach ($cols as $col => $ddl) {
            try {
                if (!$db->query("SHOW COLUMNS FROM aiverse_courses LIKE " . $db->quote($col))->fetch()) {
                    $db->exec($ddl);
                }
            } catch (\Throwable $e) {
                error_log("AiqcCourseManager ensureSchema {$col}: " . $e->getMessage());
            }
        }
        $cpCols = [
            'original_price'         => "ALTER TABLE course_purchases ADD COLUMN original_price DECIMAL(10,2) NULL AFTER purchased_at",
            'gst_rate'               => "ALTER TABLE course_purchases ADD COLUMN gst_rate DECIMAL(5,2) NOT NULL DEFAULT 18.00 AFTER discount",
            'promo_tier'             => "ALTER TABLE course_purchases ADD COLUMN promo_tier VARCHAR(32) NULL AFTER receipt_status",
            'promo_slot_number'      => "ALTER TABLE course_purchases ADD COLUMN promo_slot_number INT UNSIGNED NULL AFTER promo_tier",
            'admin_email_status'     => "ALTER TABLE course_purchases ADD COLUMN admin_email_status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending' AFTER email_last_error",
            'admin_email_sent_at'    => "ALTER TABLE course_purchases ADD COLUMN admin_email_sent_at DATETIME NULL AFTER admin_email_status",
            'admin_email_attempts'   => "ALTER TABLE course_purchases ADD COLUMN admin_email_attempts INT UNSIGNED NOT NULL DEFAULT 0 AFTER admin_email_sent_at",
            'admin_email_last_error' => "ALTER TABLE course_purchases ADD COLUMN admin_email_last_error VARCHAR(255) NULL AFTER admin_email_attempts",
        ];
        foreach ($cpCols as $col => $ddl) {
            try {
                if (!$db->query("SHOW COLUMNS FROM course_purchases LIKE " . $db->quote($col))->fetch()) {
                    $db->exec($ddl);
                }
            } catch (\Throwable $e) {
                error_log("AiqcCourseManager ensureSchema cp.{$col}: " . $e->getMessage());
            }
        }
        $apcCols = [
            'accounts_email'    => "ALTER TABLE aiqc_pricing_config ADD COLUMN accounts_email VARCHAR(190) NULL AFTER gst_bps",
            'seller_legal_name' => "ALTER TABLE aiqc_pricing_config ADD COLUMN seller_legal_name VARCHAR(190) NULL AFTER accounts_email",
            'seller_gstin'      => "ALTER TABLE aiqc_pricing_config ADD COLUMN seller_gstin VARCHAR(20) NULL AFTER seller_legal_name",
            'seller_state_code' => "ALTER TABLE aiqc_pricing_config ADD COLUMN seller_state_code VARCHAR(10) NULL AFTER seller_gstin",
            'tax_supply_mode'   => "ALTER TABLE aiqc_pricing_config ADD COLUMN tax_supply_mode ENUM('unconfigured','intra_state_cgst_sgst','inter_state_igst') NOT NULL DEFAULT 'unconfigured' AFTER seller_state_code",
        ];
        foreach ($apcCols as $col => $ddl) {
            try {
                if (!$db->query("SHOW COLUMNS FROM aiqc_pricing_config LIKE " . $db->quote($col))->fetch()) {
                    $db->exec($ddl);
                }
            } catch (\Throwable $e) {
                error_log("AiqcCourseManager ensureSchema apc.{$col}: " . $e->getMessage());
            }
        }
        try {
            $db->exec("INSERT IGNORE INTO aiqc_pricing_config (config_key) VALUES ('AIQC_2027')");
        } catch (\Throwable $e) {
            error_log("AiqcCourseManager pricing seed: " . $e->getMessage());
        }
        self::$schemaReady = true;
    }

    /**
     * Idempotently ensure ALL INDIA QUIZ CHAMPIONSHIP 2027 (parent) and 12 monthly Challengers (children) exist.
     */
    public static function ensureHierarchy(PDO $db): array
    {
        self::ensureSchema($db);
        $pStmt = $db->prepare("SELECT * FROM aiverse_courses WHERE slug = ? LIMIT 1");
        $pStmt->execute([self::PARENT_SLUG]);
        $parent = $pStmt->fetch(PDO::FETCH_ASSOC);

        $promo = self::getPromoStatus($db);
        $annualBaseInr = number_format($promo['active_annual_base_paise'] / 100, 2, '.', '');
        $monthlyBaseInr = number_format($promo['monthly_base_paise'] / 100, 2, '.', '');

        if (!$parent) {
            $ins = $db->prepare("
                INSERT INTO aiverse_courses
                    (school_id, parent_course_id, course_kind, aiqc_month_number, aiqc_upgrade_enabled, title, slug, tagline, category, level, duration, fee, apply_gst, active_from, active_until, badge, overview, status)
                VALUES (NULL, NULL, 'aiqc_annual', NULL, 1, ?, ?, ?, 'Quiz Championship', 'All Levels', '12 Months (Jan–Dec 2027)', ?, 1, '2027-01-01', '2027-12-31', 'Annual Package', ?, 'published')
            ");
            $ins->execute([
                'ALL INDIA QUIZ CHAMPIONSHIP 2027',
                self::PARENT_SLUG,
                'Complete 1-Year Annual Championship Package (All 12 Monthly Challengers)',
                $annualBaseInr,
                'Includes all 12 Monthly Challenger courses (January–December 2027), official AIQC 2027 championship eligibility, daily & weekly quizzes, cumulative year-long points toward exciting prizes, and national leaderboard rankings.',
            ]);
            $pStmt->execute([self::PARENT_SLUG]);
            $parent = $pStmt->fetch(PDO::FETCH_ASSOC);
        } else {
            if (($parent['course_kind'] ?? '') !== 'aiqc_annual' || (string)$parent['fee'] !== $annualBaseInr || (int)($parent['apply_gst'] ?? 0) !== 1) {
                $db->prepare("UPDATE aiverse_courses SET course_kind = 'aiqc_annual', fee = ?, apply_gst = 1 WHERE id = ?")
                   ->execute([$annualBaseInr, (int)$parent['id']]);
                $parent['course_kind'] = 'aiqc_annual';
                $parent['fee'] = $annualBaseInr;
                $parent['apply_gst'] = 1;
            }
        }

        $parentId = (int)$parent['id'];
        $months = [
            1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
            5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
            9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
        ];
        $children = [];
        $cSel = $db->prepare("SELECT * FROM aiverse_courses WHERE slug = ? LIMIT 1");
        $cIns = $db->prepare("
            INSERT INTO aiverse_courses
                (school_id, parent_course_id, course_kind, aiqc_month_number, title, slug, tagline, category, level, duration, fee, apply_gst, active_from, active_until, badge, overview, status)
            VALUES (NULL, ?, 'aiqc_monthly', ?, ?, ?, ?, 'Quiz Championship', 'All Levels', '1 Month', ?, 1, ?, ?, 'Monthly Challenger', ?, 'published')
        ");

        foreach ($months as $mNum => $mName) {
            $slug = strtolower($mName) . '-challenger-2027';
            $cSel->execute([$slug]);
            $child = $cSel->fetch(PDO::FETCH_ASSOC);
            if (!$child) {
                $start = sprintf('2027-%02d-01', $mNum);
                $end   = date('Y-m-t', strtotime($start));
                $cIns->execute([
                    $parentId, $mNum, "{$mName} Challenger 2027", $slug,
                    "{$mName} 2027 Monthly Challenger under All India Quiz Championship 2027",
                    $monthlyBaseInr, $start, $end,
                    "Monthly Challenger event for {$mName} 2027. Included automatically in the Annual AIQC 2027 package or available as a single individual monthly Challenger.",
                ]);
                $cSel->execute([$slug]);
                $child = $cSel->fetch(PDO::FETCH_ASSOC);
            } elseif ((int)($child['parent_course_id'] ?? 0) !== $parentId || ($child['course_kind'] ?? '') !== 'aiqc_monthly' || (string)$child['fee'] !== $monthlyBaseInr || (int)($child['apply_gst'] ?? 0) !== 1) {
                $db->prepare("UPDATE aiverse_courses SET parent_course_id = ?, course_kind = 'aiqc_monthly', aiqc_month_number = ?, fee = ?, apply_gst = 1 WHERE id = ?")
                   ->execute([$parentId, $mNum, $monthlyBaseInr, (int)$child['id']]);
                $child['parent_course_id'] = $parentId;
                $child['course_kind'] = 'aiqc_monthly';
                $child['aiqc_month_number'] = $mNum;
                $child['fee'] = $monthlyBaseInr;
                $child['apply_gst'] = 1;
            }
            $children[] = $child;
        }

        return ['parent' => $parent, 'children' => $children];
    }

    /**
     * Server-side purchase eligibility & restriction check.
     * Enforces:
     * - Annual AIQC owner cannot repurchase Annual or any included Monthly Challenger.
     * - Student with 1 active Monthly Challenger cannot purchase a second Monthly Challenger.
     * - Student with 1 Monthly Challenger MAY purchase Annual AIQC as an upgrade if enabled.
     * - Unrelated regular courses are never blocked by AIQC rules.
     */
    public static function checkPurchaseEligibility(PDO $db, int $studentUserId, int $courseId): array
    {
        self::ensureSchema($db);
        $cStmt = $db->prepare("SELECT * FROM aiverse_courses WHERE id = ? LIMIT 1");
        $cStmt->execute([$courseId]);
        $course = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (!$course) {
            return ['allowed' => false, 'reason' => 'Course not found.'];
        }
        if (($course['status'] ?? '') !== 'published') {
            return ['allowed' => false, 'reason' => 'This course is not currently available for purchase.'];
        }

        $kind = (string)($course['course_kind'] ?? 'regular');

        // Check existing active enrollment on this exact course
        $enrStmt = $db->prepare("SELECT id FROM aiverse_enrollments WHERE student_user_id = ? AND course_id = ? AND status = 'active' LIMIT 1");
        $enrStmt->execute([$studentUserId, $courseId]);
        if ($enrStmt->fetchColumn()) {
            return ['allowed' => false, 'reason' => 'You already have an active enrollment in ' . $course['title'] . '.'];
        }

        if ($kind === 'regular') {
            return ['allowed' => true, 'purchase_type' => 'regular_course', 'course' => $course];
        }

        // Check active AIQC annual entitlement
        $annStmt = $db->prepare("
            SELECT cp.id FROM course_purchases cp
            JOIN aiverse_courses c ON c.id = cp.course_id
            WHERE cp.student_user_id = ? AND c.course_kind = 'aiqc_annual'
              AND cp.payment_status = 'paid' AND cp.verification_status IN ('auto_verified','verified') AND cp.enrollment_status = 'active'
            LIMIT 1
        ");
        $annStmt->execute([$studentUserId]);
        $hasAnnual = (bool)$annStmt->fetchColumn();

        if ($hasAnnual) {
            return ['allowed' => false, 'reason' => 'You already own the Annual AIQC 2027 package, which includes all 12 monthly Challengers.'];
        }

        if ($kind === 'aiqc_monthly') {
            // Check if student already owns ANY individual monthly Challenger
            $monStmt = $db->prepare("
                SELECT c.title FROM course_purchases cp
                JOIN aiverse_courses c ON c.id = cp.course_id
                WHERE cp.student_user_id = ? AND c.course_kind = 'aiqc_monthly'
                  AND cp.payment_status = 'paid' AND cp.verification_status IN ('auto_verified','verified') AND cp.enrollment_status = 'active'
                LIMIT 1
            ");
            $monStmt->execute([$studentUserId]);
            $ownedMonth = $monStmt->fetchColumn();
            if ($ownedMonth) {
                return [
                    'allowed' => false,
                    'reason'  => "You have already purchased an individual monthly Challenger ({$ownedMonth}). Only one individual monthly Challenger is permitted; you may upgrade to the Annual AIQC 2027 package instead.",
                ];
            }
            return ['allowed' => true, 'purchase_type' => 'individual_monthly', 'course' => $course];
        }

        // $kind === 'aiqc_annual'
        if (empty($course['aiqc_upgrade_enabled'])) {
            $monStmt = $db->prepare("
                SELECT id FROM course_purchases cp
                JOIN aiverse_courses c ON c.id = cp.course_id
                WHERE cp.student_user_id = ? AND c.course_kind = 'aiqc_monthly' AND cp.enrollment_status = 'active'
                LIMIT 1
            ");
            $monStmt->execute([$studentUserId]);
            if ($monStmt->fetchColumn()) {
                return ['allowed' => false, 'reason' => 'Annual upgrade is currently disabled by administrator.'];
            }
        }
        return ['allowed' => true, 'purchase_type' => 'annual_aiqc', 'course' => $course];
    }

    /**
     * Record a verified website purchase (Razorpay) centrally, activate enrollments,
     * generate PDF receipt, and send email receipt idempotently.
     */
    public static function recordWebsitePurchase(
        PDO $db,
        int $studentUserId,
        int $courseId,
        string $orderId,
        string $paymentId,
        float $finalAmount,
        array $meta = []
    ): array {
        self::ensureSchema($db);
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            // Lock root promo config FIRST so concurrent purchases never contend on course_purchases gap locks
            $cfg = self::getPricingConfig($db, true);
            $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$studentUserId]);
            // Idempotency check
            $ex = $db->prepare("SELECT * FROM course_purchases WHERE payment_source = 'website' AND external_order_id = ? LIMIT 1 FOR UPDATE");
            $ex->execute([$orderId]);
            if ($row = $ex->fetch(PDO::FETCH_ASSOC)) {
                if ($ownTx) $db->commit();
                return $row;
            }

            $uStmt = $db->prepare("
                SELECT u.id, u.email, u.phone, COALESCE(NULLIF(s.full_name,''), u.email) AS full_name
                FROM users u LEFT JOIN students s ON s.user_id = u.id
                WHERE u.id = ? LIMIT 1
            ");
            $uStmt->execute([$studentUserId]);
            $u = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$u) {
                throw new InvalidArgumentException('Student account not found.');
            }

            $cStmt = $db->prepare("SELECT * FROM aiverse_courses WHERE id = ? LIMIT 1");
            $cStmt->execute([$courseId]);
            $course = $cStmt->fetch(PDO::FETCH_ASSOC);
            if (!$course) {
                throw new InvalidArgumentException('Course not found.');
            }

            $kind = (string)($course['course_kind'] ?? 'regular');
            $pType = $kind === 'aiqc_annual' ? 'annual_aiqc' : ($kind === 'aiqc_monthly' ? 'individual_monthly' : 'regular_course');
            $origPrice = isset($meta['original_price']) ? (float)$meta['original_price'] : (float)($meta['amount'] ?? $course['fee'] ?? $finalAmount);
            $baseAmt   = (float)($meta['amount'] ?? $course['fee'] ?? $finalAmount);
            $disc      = max(0.0, (float)($meta['discount'] ?? 0.0));
            $gstRate   = isset($meta['gst_rate']) ? (float)$meta['gst_rate'] : (!empty($course['apply_gst']) ? 18.00 : 0.00);
            $taxAmt    = max(0.0, (float)($meta['tax_amount'] ?? 0.0));
            $promoTier = $meta['promo_tier'] ?? null;
            $promoSlot = isset($meta['promo_slot_number']) ? (int)$meta['promo_slot_number'] : null;

            if ($kind === 'aiqc_annual' && !isset($meta['original_price'])) {
                $origPrice = (int)$cfg['annual_original_paise'] / 100;
            }

            $uuid    = Auth::uuid();
            $recNo   = (string)($meta['receipt_number'] ?? ('REC-IL-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $paymentId), -8))));

            $ins = $db->prepare("
                INSERT INTO course_purchases
                    (purchase_uuid, student_user_id, student_name, student_email, student_mobile, course_id, course_name, parent_course_id,
                     purchase_type, payment_source, external_order_id, gateway_reference, purchased_at,
                     original_price, amount, discount, gst_rate, tax_amount, final_amount, currency,
                     payment_status, verification_status, enrollment_status, verified_at, receipt_number, promo_tier, promo_slot_number)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'website', ?, ?, NOW(), ?, ?, ?, ?, ?, ?, 'INR', 'paid', 'auto_verified', 'active', NOW(), ?, ?, ?)
            ");
            $ins->execute([
                $uuid, $studentUserId, (string)$u['full_name'], (string)$u['email'], $u['phone'] ?: null,
                $courseId, (string)$course['title'], !empty($course['parent_course_id']) ? (int)$course['parent_course_id'] : null,
                $pType, $orderId, $paymentId, $origPrice, $baseAmt, $disc, $gstRate, $taxAmt, $finalAmount, $recNo, $promoTier, $promoSlot,
            ]);
            $purchaseId = (int)$db->lastInsertId();

            if ($kind === 'aiqc_annual') {
                $consumed = self::consumePromoSlot($db, $studentUserId, $orderId, $purchaseId);
                if (!empty($consumed['tier'])) {
                    $promoTier = $consumed['tier'];
                    $promoSlot = $consumed['slot_number'];
                    $db->prepare("UPDATE course_purchases SET promo_tier = ?, promo_slot_number = ? WHERE id = ?")
                       ->execute([$promoTier, $promoSlot, $purchaseId]);
                }
            }

            $includedNames = self::activatePurchaseEnrollments($db, $purchaseId, $studentUserId, $course, $pType, null);

            $db->prepare("INSERT INTO course_purchase_history (purchase_id, actor_user_id, action, previous_value, new_value, reason) VALUES (?, ?, 'website_payment_verified', NULL, 'paid/active', ?)")
               ->execute([$purchaseId, $studentUserId, "Razorpay {$paymentId}"]);

            if ($ownTx) {
                $db->commit();
                PurchaseReceipt::generatePdf($db, $purchaseId, $includedNames);
                PurchaseReceipt::sendEmailReceipt($db, $purchaseId, false, $includedNames);
            }

            $res = $db->prepare("SELECT * FROM course_purchases WHERE id = ?");
            $res->execute([$purchaseId]);
            return $res->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Record a Classplus purchase (manual admin entry). Never activates before verification.
     */
    public static function recordClassplusPurchase(PDO $db, int $adminId, array $input, ?array $evidenceFile = null, bool $verifyImmediately = false): array
    {
        self::ensureSchema($db);
        $studentId = (int)($input['student_user_id'] ?? 0);
        $courseId  = (int)($input['course_id'] ?? 0);
        $extOrder  = strtoupper(trim((string)($input['external_order_id'] ?? '')));
        $gwRef     = trim((string)($input['gateway_reference'] ?? ''));
        $pDate     = trim((string)($input['purchased_at'] ?? date('Y-m-d H:i:s')));
        $baseAmt   = max(0.0, (float)($input['amount'] ?? 0));
        $disc      = max(0.0, (float)($input['discount'] ?? 0));
        $taxAmt    = max(0.0, (float)($input['tax_amount'] ?? 0));
        $handFee   = max(0.0, (float)($input['handling_fee'] ?? 0));
        $handTax   = max(0.0, (float)($input['handling_tax'] ?? 0));
        $finalAmt  = max(0.0, (float)($input['final_amount'] ?? 0));
        $taxJson   = json_encode(['handling_fee' => $handFee, 'handling_tax' => $handTax], JSON_THROW_ON_ERROR);
        $notes     = trim((string)($input['notes'] ?? ''));

        if ($studentId <= 0 || $courseId <= 0 || $extOrder === '') {
            throw new InvalidArgumentException('Student, course, and QUIZWIZ Application transaction reference are required.');
        }

        $elig = self::checkPurchaseEligibility($db, $studentId, $courseId);
        if (empty($elig['allowed'])) {
            throw new InvalidArgumentException((string)($elig['reason'] ?? 'Student is not eligible for this purchase.'));
        }
        $course = $elig['course'];
        $pType  = (string)$elig['purchase_type'];

        $evidenceRel = null;
        if ($evidenceFile !== null && (int)($evidenceFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $vf = AiqcVerification::validateUploadedFile($evidenceFile);
            $uname = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $vf['ext'];
            $evidenceRel = Storage::putPrivate('classplus_receipts/' . $studentId, $vf['tmp'], $uname);
            if (!$evidenceRel) {
                throw new \RuntimeException('Failed to store QUIZWIZ Application receipt document.');
            }
        }

        $db->beginTransaction();
        try {
            $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$studentId]);
            $dup = $db->prepare("SELECT id FROM course_purchases WHERE payment_source = 'classplus' AND external_order_id = ? LIMIT 1");
            $dup->execute([$extOrder]);
            if ($dup->fetchColumn()) {
                throw new InvalidArgumentException("Duplicate QUIZWIZ Application transaction reference: {$extOrder} already exists.");
            }

            $uStmt = $db->prepare("
                SELECT u.id, u.email, u.phone, COALESCE(NULLIF(s.full_name,''), u.email) AS full_name
                FROM users u LEFT JOIN students s ON s.user_id = u.id
                WHERE u.id = ? LIMIT 1
            ");
            $uStmt->execute([$studentId]);
            $u = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$u) {
                throw new InvalidArgumentException('Student account not found.');
            }

            $uuid = Auth::uuid();
            $recNo = 'REC-CP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $ins = $db->prepare("
                INSERT INTO course_purchases
                    (purchase_uuid, student_user_id, student_name, student_email, student_mobile, course_id, course_name, parent_course_id,
                     purchase_type, payment_source, external_order_id, gateway_reference, purchased_at,
                     amount, discount, tax_amount, tax_details_json, final_amount, currency,
                     payment_status, verification_status, enrollment_status, receipt_number, evidence_path, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'classplus', ?, ?, ?, ?, ?, ?, ?, ?, 'INR', 'under_review', 'pending_verification', 'pending', ?, ?, ?)
            ");
            $ins->execute([
                $uuid, $studentId, (string)$u['full_name'], (string)$u['email'], $u['phone'] ?: null,
                $courseId, (string)$course['title'], !empty($course['parent_course_id']) ? (int)$course['parent_course_id'] : null,
                $pType, $extOrder, $gwRef !== '' ? $gwRef : null, $pDate,
                $baseAmt > 0 ? $baseAmt : $finalAmt, $disc, $taxAmt, $taxJson, $finalAmt,
                $recNo, $evidenceRel, $notes !== '' ? $notes : null,
            ]);
            $purchaseId = (int)$db->lastInsertId();

            $db->prepare("INSERT INTO course_purchase_history (purchase_id, actor_user_id, action, previous_value, new_value, reason) VALUES (?, ?, 'classplus_recorded', NULL, 'under_review/pending_verification', ?)")
               ->execute([$purchaseId, $adminId, $notes !== '' ? $notes : 'QUIZWIZ Application purchase recorded by admin']);

            $db->commit();

            if ($verifyImmediately) {
                return self::verifyClassplusPurchase($db, $purchaseId, $adminId, 'verify', $notes ?: 'Verified upon entry');
            }
            $r = $db->prepare("SELECT * FROM course_purchases WHERE id = ?");
            $r->execute([$purchaseId]);
            return $r->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function verifyClassplusPurchase(PDO $db, int $purchaseId, int $adminId, string $decision, string $reason = ''): array
    {
        self::ensureSchema($db);
        if (!in_array($decision, ['verify', 'reject'], true)) {
            throw new InvalidArgumentException('Invalid verification decision.');
        }

        $db->beginTransaction();
        try {
            // Acquire root promo lock FIRST to match recordWebsitePurchase & reserveAnnualCheckoutQuote lock order
            self::getPricingConfig($db, true);
            $stmt = $db->prepare("SELECT * FROM course_purchases WHERE id = ? FOR UPDATE");
            $stmt->execute([$purchaseId]);
            $p = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                throw new InvalidArgumentException('Purchase record not found.');
            }
            $prev = "{$p['payment_status']}/{$p['verification_status']}/{$p['enrollment_status']}";

            $includedNames = [];
            if ($decision === 'verify') {
                if (($p['verification_status'] ?? '') === 'verified' && ($p['enrollment_status'] ?? '') === 'active') {
                    $db->commit();
                    return $p;
                }
                $cStmt = $db->prepare("SELECT * FROM aiverse_courses WHERE id = ? LIMIT 1");
                $cStmt->execute([(int)$p['course_id']]);
                $course = $cStmt->fetch(PDO::FETCH_ASSOC);
                if (!$course) {
                    throw new InvalidArgumentException('Course not found.');
                }

                $db->prepare("
                    UPDATE course_purchases
                    SET payment_status = 'paid', verification_status = 'verified', enrollment_status = 'active',
                        verified_by = ?, verified_at = NOW()
                    WHERE id = ?
                ")->execute([$adminId, $purchaseId]);

                $includedNames = self::activatePurchaseEnrollments($db, $purchaseId, (int)$p['student_user_id'], $course, (string)$p['purchase_type'], $adminId);

                $db->prepare("INSERT INTO course_purchase_history (purchase_id, actor_user_id, action, previous_value, new_value, reason) VALUES (?, ?, 'classplus_verified', ?, 'paid/verified/active', ?)")
                   ->execute([$purchaseId, $adminId, $prev, $reason ?: 'Manually verified by administrator']);
            } else {
                if (trim($reason) === '') {
                    throw new InvalidArgumentException('A rejection reason is required.');
                }
                $db->prepare("
                    UPDATE course_purchases
                    SET payment_status = 'cancelled', verification_status = 'rejected', enrollment_status = 'cancelled',
                        verified_by = ?, verified_at = NOW()
                    WHERE id = ?
                ")->execute([$adminId, $purchaseId]);

                // Revoke any entitlements/enrollments previously granted by this purchase
                $db->prepare("UPDATE course_purchase_entitlements SET status = 'cancelled' WHERE purchase_id = ?")
                   ->execute([$purchaseId]);
                $db->prepare("
                    UPDATE aiverse_enrollments ae
                    JOIN course_purchase_entitlements cpe ON cpe.enrollment_id = ae.id
                    LEFT JOIN course_purchase_entitlements other
                      ON other.student_user_id = cpe.student_user_id
                     AND other.course_id = cpe.course_id
                     AND other.purchase_id != cpe.purchase_id
                     AND other.status = 'active'
                    SET ae.status = 'cancelled'
                    WHERE cpe.purchase_id = ? AND other.id IS NULL
                ")->execute([$purchaseId]);

                $db->prepare("INSERT INTO course_purchase_history (purchase_id, actor_user_id, action, previous_value, new_value, reason) VALUES (?, ?, 'classplus_rejected', ?, 'cancelled/rejected/cancelled', ?)")
                   ->execute([$purchaseId, $adminId, $prev, $reason]);
            }

            $db->commit();

            if ($decision === 'verify') {
                PurchaseReceipt::generatePdf($db, $purchaseId, $includedNames);
                PurchaseReceipt::sendEmailReceipt($db, $purchaseId, false, $includedNames);
            }

            $r = $db->prepare("SELECT * FROM course_purchases WHERE id = ?");
            $r->execute([$purchaseId]);
            return $r->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function refundOrCancelPurchase(PDO $db, int $purchaseId, int $adminId, string $newStatus, string $reason): array
    {
        self::ensureSchema($db);
        if (!in_array($newStatus, ['refunded', 'partially_refunded', 'cancelled'], true) || trim($reason) === '') {
            throw new InvalidArgumentException('Valid status (refunded/partially_refunded/cancelled) and reason are required.');
        }

        $db->beginTransaction();
        try {
            // Acquire root promo lock FIRST to match recordWebsitePurchase & reserveAnnualCheckoutQuote lock order
            self::getPricingConfig($db, true);
            $stmt = $db->prepare("SELECT * FROM course_purchases WHERE id = ? FOR UPDATE");
            $stmt->execute([$purchaseId]);
            $p = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                throw new InvalidArgumentException('Purchase not found.');
            }
            $prev = "{$p['payment_status']}/{$p['enrollment_status']}";
            $enrStatus = ($newStatus === 'partially_refunded') ? 'active' : ($newStatus === 'refunded' ? 'refunded' : 'cancelled');

            $db->prepare("UPDATE course_purchases SET payment_status = ?, enrollment_status = ? WHERE id = ?")
               ->execute([$newStatus, $enrStatus, $purchaseId]);

            if ($enrStatus !== 'active') {
                $db->prepare("UPDATE course_purchase_entitlements SET status = ? WHERE purchase_id = ?")
                   ->execute([$enrStatus, $purchaseId]);
                // Only cancel aiverse_enrollments if no other active purchase grants the same course
                $db->prepare("
                    UPDATE aiverse_enrollments ae
                    JOIN course_purchase_entitlements cpe ON cpe.enrollment_id = ae.id
                    LEFT JOIN course_purchase_entitlements other
                      ON other.student_user_id = cpe.student_user_id
                     AND other.course_id = cpe.course_id
                     AND other.purchase_id != cpe.purchase_id
                     AND other.status = 'active'
                    SET ae.status = 'cancelled'
                    WHERE cpe.purchase_id = ? AND other.id IS NULL
                ")->execute([$purchaseId]);

                // Revoke official AIQC championship entitlement if no other active AIQC purchase remains
                $studentUid = (int)$p['student_user_id'];
                if (in_array((string)($p['purchase_type'] ?? ''), ['annual_aiqc', 'individual_monthly'], true)) {
                    $otherAiqc = $db->prepare("
                        SELECT id FROM course_purchases
                        WHERE student_user_id = ? AND id != ?
                          AND purchase_type IN ('annual_aiqc', 'individual_monthly')
                          AND payment_status = 'paid'
                          AND verification_status IN ('auto_verified', 'verified')
                          AND enrollment_status = 'active'
                        LIMIT 1
                    ");
                    $otherAiqc->execute([$studentUid, $purchaseId]);
                    if (!$otherAiqc->fetchColumn()) {
                        try {
                            $entSt = $db->prepare("SELECT id, status FROM aiqc_entitlements WHERE student_user_id = ? AND status = 'active' FOR UPDATE");
                            $entSt->execute([$studentUid]);
                            while ($entRow = $entSt->fetch(PDO::FETCH_ASSOC)) {
                                $db->prepare("UPDATE aiqc_entitlements SET status = 'revoked' WHERE id = ?")
                                   ->execute([(int)$entRow['id']]);
                                $db->prepare("INSERT INTO aiqc_entitlement_history (entitlement_id, actor_user_id, from_status, to_status, reason) VALUES (?, ?, ?, 'revoked', ?)")
                                   ->execute([(int)$entRow['id'], $adminId, (string)$entRow['status'], "Purchase #{$purchaseId} {$newStatus}: {$reason}"]);
                            }
                        } catch (\Throwable $entEx) {
                            // aiqc_entitlements table may not be initialized in isolated unit tests
                        }
                    }
                }

                // Release consumed intro_500 promo slot on full refund/cancellation (aiqc_pricing_config already locked)
                if (($p['promo_tier'] ?? '') === 'intro_500') {
                    $db->prepare("
                        UPDATE aiqc_promo_allocations
                        SET status = 'released', slot_number = NULL
                        WHERE purchase_id = ? AND status = 'consumed'
                    ")->execute([$purchaseId]);
                }
            }

            $db->prepare("INSERT INTO course_purchase_history (purchase_id, actor_user_id, action, previous_value, new_value, reason) VALUES (?, ?, 'status_updated', ?, ?, ?)")
               ->execute([$purchaseId, $adminId, $prev, "{$newStatus}/{$enrStatus}", $reason]);

            $db->commit();
            self::invalidatePromoCache();
            $r = $db->prepare("SELECT * FROM course_purchases WHERE id = ?");
            $r->execute([$purchaseId]);
            return $r->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private static function activatePurchaseEnrollments(PDO $db, int $purchaseId, int $studentUserId, array $course, string $purchaseType, ?int $adminId): array
    {
        $includedNames = [];
        $courseId = (int)$course['id'];

        $upsertEnrollment = static function (int $cid, ?int $parentCid, string $kind) use ($db, $purchaseId, $studentUserId): void {
            $chk = $db->prepare("SELECT id FROM aiverse_enrollments WHERE student_user_id = ? AND course_id = ? LIMIT 1");
            $chk->execute([$studentUserId, $cid]);
            $enrId = (int)($chk->fetchColumn() ?: 0);
            if ($enrId > 0) {
                $db->prepare("UPDATE aiverse_enrollments SET status = 'active' WHERE id = ?")->execute([$enrId]);
            } else {
                $db->prepare("INSERT INTO aiverse_enrollments (student_user_id, course_id, status, notes) VALUES (?, ?, 'active', ?)")
                   ->execute([$studentUserId, $cid, "Purchase #{$purchaseId} ({$kind})"]);
                $enrId = (int)$db->lastInsertId();
            }
            $db->prepare("
                INSERT INTO course_purchase_entitlements (purchase_id, student_user_id, course_id, parent_course_id, enrollment_id, entitlement_kind, status)
                VALUES (?, ?, ?, ?, ?, ?, 'active')
                ON DUPLICATE KEY UPDATE enrollment_id = VALUES(enrollment_id), status = 'active'
            ")->execute([$purchaseId, $studentUserId, $cid, $parentCid, $enrId, $kind]);
        };

        if ($purchaseType === 'annual_aiqc') {
            $upsertEnrollment($courseId, null, 'annual_parent');
            $cStmt = $db->prepare("SELECT id, title FROM aiverse_courses WHERE parent_course_id = ? AND course_kind = 'aiqc_monthly' ORDER BY aiqc_month_number ASC");
            $cStmt->execute([$courseId]);
            foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $child) {
                $upsertEnrollment((int)$child['id'], $courseId, 'monthly_child');
                $includedNames[] = (string)$child['title'];
            }
        } else {
            $parentCid = !empty($course['parent_course_id']) ? (int)$course['parent_course_id'] : null;
            $kind = $purchaseType === 'individual_monthly' ? 'monthly_child' : 'regular';
            $upsertEnrollment($courseId, $parentCid, $kind);
        }

        return $includedNames;
    }

    public static function listPurchases(PDO $db, array $filters = []): array
    {
        self::ensureSchema($db);
        $sql = "SELECT * FROM course_purchases WHERE 1=1";
        $params = [];
        if (!empty($filters['source']) && in_array($filters['source'], ['website', 'classplus'], true)) {
            $sql .= " AND payment_source = ?";
            $params[] = $filters['source'];
        }
        if (!empty($filters['payment_status'])) {
            $sql .= " AND payment_status = ?";
            $params[] = $filters['payment_status'];
        }
        if (!empty($filters['enrollment_status'])) {
            $sql .= " AND enrollment_status = ?";
            $params[] = $filters['enrollment_status'];
        }
        if (!empty($filters['course_id'])) {
            $sql .= " AND course_id = ?";
            $params[] = (int)$filters['course_id'];
        }
        if (!empty($filters['parent_course_id'])) {
            $sql .= " AND (parent_course_id = ? OR course_id = ?)";
            $params[] = (int)$filters['parent_course_id'];
            $params[] = (int)$filters['parent_course_id'];
        }
        if (!empty($filters['date_from'])) {
            $sql .= " AND purchased_at >= ?";
            $params[] = $filters['date_from'] . ' 00:00:00';
        }
        if (!empty($filters['date_to'])) {
            $sql .= " AND purchased_at <= ?";
            $params[] = $filters['date_to'] . ' 23:59:59';
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $sql .= " AND (student_name LIKE ? OR student_email LIKE ? OR student_mobile LIKE ? OR external_order_id LIKE ? OR receipt_number LIKE ?)";
            array_push($params, $like, $like, $like, $like, $like);
        }
        $sql .= " ORDER BY id DESC LIMIT 250";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getStudentPurchases(PDO $db, int $studentUserId): array
    {
        self::ensureSchema($db);
        $stmt = $db->prepare("SELECT * FROM course_purchases WHERE student_user_id = ? ORDER BY id DESC LIMIT 100");
        $stmt->execute([$studentUserId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getStudentAiqcOverview(PDO $db, int $studentUserId): array
    {
        $hier = self::ensureHierarchy($db);
        $purchases = self::getStudentPurchases($db, $studentUserId);

        $hasAnnual = false;
        $ownedMonthlyId = null;
        foreach ($purchases as $p) {
            if ($p['payment_status'] === 'paid' && in_array($p['verification_status'], ['auto_verified', 'verified'], true) && $p['enrollment_status'] === 'active') {
                if ($p['purchase_type'] === 'annual_aiqc') {
                    $hasAnnual = true;
                } elseif ($p['purchase_type'] === 'individual_monthly' && !$ownedMonthlyId) {
                    $ownedMonthlyId = (int)$p['course_id'];
                }
            }
        }

        // Also check active enrollments directly
        $enrStmt = $db->prepare("SELECT course_id FROM aiverse_enrollments WHERE student_user_id = ? AND status = 'active'");
        $enrStmt->execute([$studentUserId]);
        $enrolledIds = array_map('intval', $enrStmt->fetchAll(PDO::FETCH_COLUMN));

        return [
            'parent'           => $hier['parent'],
            'children'         => $hier['children'],
            'has_annual'       => $hasAnnual || in_array((int)$hier['parent']['id'], $enrolledIds, true),
            'owned_monthly_id' => $ownedMonthlyId,
            'enrolled_ids'     => $enrolledIds,
            'purchases'        => $purchases,
        ];
    }

    public static function getPricingConfig(PDO $db, bool $forUpdate = false): array
    {
        self::ensureSchema($db);
        $sql = "SELECT * FROM aiqc_pricing_config WHERE config_key = 'AIQC_2027' LIMIT 1" . ($forUpdate ? " FOR UPDATE" : "");
        $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $db->exec("INSERT IGNORE INTO aiqc_pricing_config (config_key) VALUES ('AIQC_2027')");
            $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
        }
        return $row ?: [
            'config_key' => 'AIQC_2027',
            'monthly_base_paise' => 10000,
            'annual_original_paise' => 200000,
            'annual_intro_discount_paise' => 150000,
            'annual_intro_base_paise' => 50000,
            'annual_regular_discount_paise' => 80000,
            'annual_regular_base_paise' => 120000,
            'promo_limit' => 1000,
            'promo_enabled' => 1,
            'gst_bps' => 1800,
        ];
    }

    public static function invalidatePromoCache(): void
    {
        if (class_exists('\\App\\Cache')) {
            \App\Cache::forget(self::PROMO_CACHE_KEY);
        }
    }

    public static function getPromoStatus(PDO $db, bool $bypassCache = false): array
    {
        if (!$bypassCache && class_exists('\\App\\Cache')) {
            $cached = \App\Cache::get(self::PROMO_CACHE_KEY);
            if (is_array($cached) && isset($cached['promo_limit'], $cached['active_tier'])) {
                return $cached;
            }
        }

        $cfg = self::getPricingConfig($db, false);
        try {
            $db->exec("UPDATE aiqc_promo_allocations SET status = 'released' WHERE status = 'reserved' AND expires_at IS NOT NULL AND expires_at <= CURRENT_TIMESTAMP");
        } catch (\Throwable $e) {
        }

        $consumedIntro = (int)$db->query("SELECT COUNT(*) FROM aiqc_promo_allocations WHERE status = 'consumed' AND tier = 'intro_500'")->fetchColumn();
        $consumedRegular = (int)$db->query("SELECT COUNT(*) FROM aiqc_promo_allocations WHERE status = 'consumed' AND tier = 'regular_1200'")->fetchColumn();
        $activeReserved = (int)$db->query("SELECT COUNT(*) FROM aiqc_promo_allocations WHERE status = 'reserved' AND tier = 'intro_500' AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)")->fetchColumn();

        $limit = max(0, (int)$cfg['promo_limit']);
        $enabled = !empty($cfg['promo_enabled']);
        $effectiveTaken = $consumedIntro + $activeReserved;
        $isIntroActive = $enabled && ($effectiveTaken < $limit);
        $slotsRemaining = $enabled ? max(0, $limit - $effectiveTaken) : 0;

        $activeBasePaise = $isIntroActive ? (int)$cfg['annual_intro_base_paise'] : (int)$cfg['annual_regular_base_paise'];
        $activeDiscountPaise = $isIntroActive ? (int)$cfg['annual_intro_discount_paise'] : (int)$cfg['annual_regular_discount_paise'];
        $gstBps = (int)$cfg['gst_bps'];
        $activeTaxPaise = (int)intdiv($activeBasePaise * $gstBps + 5000, 10000);

        $monthlyBasePaise = (int)$cfg['monthly_base_paise'];
        $monthlyTaxPaise = (int)intdiv($monthlyBasePaise * $gstBps + 5000, 10000);

        $status = [
            'config' => $cfg,
            'promo_enabled' => $enabled,
            'promo_limit' => $limit,
            'consumed_intro_count' => $consumedIntro,
            'consumed_regular_count' => $consumedRegular,
            'active_reserved_count' => $activeReserved,
            'slots_remaining' => $slotsRemaining,
            'is_intro_active' => $isIntroActive,
            'active_tier' => $isIntroActive ? 'intro_500' : 'regular_1200',
            'annual_original_paise' => (int)$cfg['annual_original_paise'],
            'active_annual_discount_paise' => $activeDiscountPaise,
            'active_annual_base_paise' => $activeBasePaise,
            'active_annual_tax_paise' => $activeTaxPaise,
            'active_annual_final_paise' => $activeBasePaise + $activeTaxPaise,
            'monthly_base_paise' => $monthlyBasePaise,
            'monthly_tax_paise' => $monthlyTaxPaise,
            'monthly_final_paise' => $monthlyBasePaise + $monthlyTaxPaise,
            'gst_bps' => $gstBps,
        ];
        if (class_exists('\\App\\Cache')) {
            \App\Cache::set(self::PROMO_CACHE_KEY, $status, 30);
        }
        return $status;
    }

    public static function updatePricingConfig(PDO $db, int $adminId, array $input, string $reason = ''): array
    {
        $ownTx = !$db->inTransaction();
        if ($ownTx) {
            $db->beginTransaction();
        }
        try {
            $old = self::getPricingConfig($db, true);
            $monthlyBasePaise = (int)round(((float)($input['monthly_base_inr'] ?? ($old['monthly_base_paise'] / 100))) * 100);
            $annualOrigPaise = (int)round(((float)($input['annual_original_inr'] ?? ($old['annual_original_paise'] / 100))) * 100);
            $introDiscPaise = (int)round(((float)($input['annual_intro_discount_inr'] ?? ($old['annual_intro_discount_paise'] / 100))) * 100);
            $regDiscPaise = (int)round(((float)($input['annual_regular_discount_inr'] ?? ($old['annual_regular_discount_paise'] / 100))) * 100);
            $promoLimit = max(0, (int)($input['promo_limit'] ?? $old['promo_limit']));
            $promoEnabled = !empty($input['promo_enabled']) ? 1 : 0;
            $gstBps = max(0, min(5000, (int)round(((float)($input['gst_percent'] ?? ($old['gst_bps'] / 100))) * 100)));

            $introBasePaise = $annualOrigPaise - $introDiscPaise;
            $regBasePaise = $annualOrigPaise - $regDiscPaise;
            if ($monthlyBasePaise <= 0 || $annualOrigPaise <= 0 || $introBasePaise <= 0 || $regBasePaise <= 0 || $introDiscPaise < 0 || $regDiscPaise < 0) {
                throw new InvalidArgumentException('Invalid pricing values: base prices must be positive and discounts cannot exceed original price.');
            }

            $accountsEmail = array_key_exists('accounts_email', $input)
                ? trim((string)$input['accounts_email'])
                : trim((string)($old['accounts_email'] ?? ''));
            if ($accountsEmail !== '' && !filter_var($accountsEmail, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Invalid accounts email address.');
            }

            $sellerLegalName = array_key_exists('seller_legal_name', $input)
                ? trim((string)$input['seller_legal_name'])
                : trim((string)($old['seller_legal_name'] ?? ''));
            $sellerGstin = array_key_exists('seller_gstin', $input)
                ? strtoupper(trim((string)$input['seller_gstin']))
                : strtoupper(trim((string)($old['seller_gstin'] ?? '')));
            if ($sellerGstin !== '' && !preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $sellerGstin)) {
                throw new InvalidArgumentException('Invalid Seller GSTIN format.');
            }
            $sellerStateCode = array_key_exists('seller_state_code', $input)
                ? trim((string)$input['seller_state_code'])
                : trim((string)($old['seller_state_code'] ?? ''));
            $taxSupplyMode = array_key_exists('tax_supply_mode', $input)
                ? trim((string)$input['tax_supply_mode'])
                : (string)($old['tax_supply_mode'] ?? 'unconfigured');
            if (!in_array($taxSupplyMode, ['unconfigured', 'intra_state_cgst_sgst', 'inter_state_igst'], true)) {
                $taxSupplyMode = 'unconfigured';
            }

            $db->prepare("
                UPDATE aiqc_pricing_config
                SET monthly_base_paise = ?, annual_original_paise = ?, annual_intro_discount_paise = ?, annual_intro_base_paise = ?,
                    annual_regular_discount_paise = ?, annual_regular_base_paise = ?, promo_limit = ?, promo_enabled = ?, gst_bps = ?,
                    accounts_email = ?, seller_legal_name = ?, seller_gstin = ?, seller_state_code = ?, tax_supply_mode = ?, updated_by = ?
                WHERE config_key = 'AIQC_2027'
            ")->execute([
                $monthlyBasePaise, $annualOrigPaise, $introDiscPaise, $introBasePaise, $regDiscPaise, $regBasePaise,
                $promoLimit, $promoEnabled, $gstBps,
                $accountsEmail !== '' ? $accountsEmail : null,
                $sellerLegalName !== '' ? $sellerLegalName : null,
                $sellerGstin !== '' ? $sellerGstin : null,
                $sellerStateCode !== '' ? $sellerStateCode : null,
                $taxSupplyMode,
                $adminId,
            ]);

            $new = self::getPricingConfig($db, false);
            $db->prepare("INSERT INTO aiqc_pricing_audit (config_key, admin_user_id, previous_json, new_json, reason) VALUES ('AIQC_2027', ?, ?, ?, ?)")
               ->execute([$adminId, json_encode($old, JSON_THROW_ON_ERROR), json_encode($new, JSON_THROW_ON_ERROR), $reason ?: null]);

            if ($ownTx) {
                $db->commit();
            }
            self::invalidatePromoCache();
            self::ensureHierarchy($db);
            return $new;
        } catch (\Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function getPricingAudit(PDO $db, int $limit = 25): array
    {
        self::ensureSchema($db);
        $stmt = $db->prepare("
            SELECT a.*, u.email AS admin_name
            FROM aiqc_pricing_audit a
            LEFT JOIN users u ON u.id = a.admin_user_id
            ORDER BY a.id DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function quoteCourseCheckout(PDO $db, int $studentUserId, int $courseId): array
    {
        $elig = self::checkPurchaseEligibility($db, $studentUserId, $courseId);
        if (empty($elig['allowed'])) {
            return $elig;
        }
        $course = $elig['course'];
        $kind = (string)($course['course_kind'] ?? 'regular');
        $promo = self::getPromoStatus($db);
        $gstBps = $promo['gst_bps'];

        if ($kind === 'aiqc_annual') {
            $orig = $promo['annual_original_paise'];
            $disc = $promo['active_annual_discount_paise'];
            $base = $promo['active_annual_base_paise'];
            $tax = $promo['active_annual_tax_paise'];
            $final = $promo['active_annual_final_paise'];
            $tier = $promo['active_tier'];
        } elseif ($kind === 'aiqc_monthly') {
            $orig = $promo['monthly_base_paise'];
            $disc = 0;
            $base = $promo['monthly_base_paise'];
            $tax = $promo['monthly_tax_paise'];
            $final = $promo['monthly_final_paise'];
            $tier = 'monthly_100';
        } else {
            $base = (int)round(((float)($course['fee'] ?? 0)) * 100);
            $orig = $base;
            $disc = 0;
            $applyGst = !empty($course['apply_gst']);
            $gstBps = $applyGst ? $gstBps : 0;
            $tax = $applyGst ? (int)intdiv($base * $gstBps + 5000, 10000) : 0;
            $final = $base + $tax;
            $tier = null;
        }

        return [
            'allowed' => true,
            'course' => $course,
            'purchase_type' => $elig['purchase_type'],
            'course_kind' => $kind,
            'promo_tier' => $tier,
            'original_paise' => $orig,
            'discount_paise' => $disc,
            'base_paise' => $base,
            'gst_bps' => $gstBps,
            'gst_rate' => $gstBps / 100,
            'tax_paise' => $tax,
            'final_paise' => $final,
            'final_inr' => $final / 100,
        ];
    }

    /**
     * Execute a self-contained DB transaction with bounded retry on transient InnoDB deadlocks (SQLSTATE 40001 / 1213).
     * Never retries validation, authorization, or non-deadlock errors, and must only wrap side-effect-free DB work.
     */
    private static function runWithDeadlockRetry(PDO $db, callable $fn, int $maxAttempts = 4): mixed
    {
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $db->beginTransaction();
            try {
                $result = $fn();
                if ($db->inTransaction()) {
                    $db->commit();
                }
                return $result;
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
        throw new \RuntimeException('Deadlock retry exhausted.');
    }

    /**
     * Atomically lock pricing config FIRST, verify remaining slots, and reserve an annual promo slot BEFORE Razorpay order creation.
     * Lock order: aiqc_pricing_config (FOR UPDATE) -> aiqc_promo_allocations.
     */
    public static function reserveAnnualCheckoutQuote(PDO $db, int $studentUserId, int $courseId, string $tempOrderRef, int $ttlMinutes = 30): array
    {
        $ownTx = !$db->inTransaction();
        $work = static function () use ($db, $studentUserId, $tempOrderRef, $ttlMinutes): array {
            // Acquire root promo lock FIRST to prevent gap-lock deadlocks on aiqc_promo_allocations
            $cfg = self::getPricingConfig($db, true);
            $db->exec("UPDATE aiqc_promo_allocations SET status = 'released' WHERE status = 'reserved' AND expires_at IS NOT NULL AND expires_at <= NOW()");
            $consumed = (int)$db->query("SELECT COUNT(*) FROM aiqc_promo_allocations WHERE status = 'consumed' AND tier = 'intro_500'")->fetchColumn();
            $reserved = (int)$db->query("SELECT COUNT(*) FROM aiqc_promo_allocations WHERE status = 'reserved' AND tier = 'intro_500' AND (expires_at IS NULL OR expires_at > NOW())")->fetchColumn();

            $isIntro = !empty($cfg['promo_enabled']) && (($consumed + $reserved) < (int)$cfg['promo_limit']);
            $tier = $isIntro ? 'intro_500' : 'regular_1200';
            $orig = (int)$cfg['annual_original_paise'];
            $disc = $isIntro ? (int)$cfg['annual_intro_discount_paise'] : (int)$cfg['annual_regular_discount_paise'];
            $base = $isIntro ? (int)$cfg['annual_intro_base_paise'] : (int)$cfg['annual_regular_base_paise'];
            $gstBps = (int)$cfg['gst_bps'];
            $tax = (int)intdiv($base * $gstBps + 5000, 10000);
            $final = $base + $tax;

            $db->prepare("
                INSERT INTO aiqc_promo_allocations (slot_number, student_user_id, order_id, tier, status, expires_at)
                VALUES (NULL, ?, ?, ?, 'reserved', DATE_ADD(NOW(), INTERVAL ? MINUTE))
            ")->execute([$studentUserId, $tempOrderRef, $tier, max(5, $ttlMinutes)]);
            $allocId = (int)$db->lastInsertId();

            return [
                'allocation_id' => $allocId,
                'promo_tier' => $tier,
                'original_paise' => $orig,
                'discount_paise' => $disc,
                'base_paise' => $base,
                'gst_bps' => $gstBps,
                'gst_rate' => $gstBps / 100,
                'tax_paise' => $tax,
                'final_paise' => $final,
                'final_inr' => $final / 100,
            ];
        };

        $reservedData = $ownTx ? self::runWithDeadlockRetry($db, $work) : $work();
        self::invalidatePromoCache();

        $quote = self::quoteCourseCheckout($db, $studentUserId, $courseId);
        return array_merge($quote, $reservedData);
    }

    public static function bindPromoOrderRef(PDO $db, int $allocationId, string $razorpayOrderId): void
    {
        if ($allocationId <= 0 || $razorpayOrderId === '') {
            return;
        }
        $db->prepare("UPDATE aiqc_promo_allocations SET order_id = ? WHERE id = ?")->execute([$razorpayOrderId, $allocationId]);
    }

    public static function releasePromoReservation(PDO $db, int $allocationId): void
    {
        if ($allocationId <= 0) {
            return;
        }
        $db->prepare("UPDATE aiqc_promo_allocations SET status = 'released' WHERE id = ? AND status = 'reserved'")->execute([$allocationId]);
        self::invalidatePromoCache();
    }

    public static function consumePromoSlot(PDO $db, int $studentUserId, string $orderId, int $purchaseId): array
    {
        $cfg = self::getPricingConfig($db, true);
        $limit = max(0, (int)$cfg['promo_limit']);
        $enabled = !empty($cfg['promo_enabled']);

        $sel = $db->prepare("SELECT * FROM aiqc_promo_allocations WHERE order_id = ? LIMIT 1 FOR UPDATE");
        $sel->execute([$orderId]);
        $alloc = $sel->fetch(PDO::FETCH_ASSOC);

        $consumed = (int)$db->query("SELECT COUNT(*) FROM aiqc_promo_allocations WHERE status = 'consumed' AND tier = 'intro_500'")->fetchColumn();
        $slotNumber = null;
        $tier = 'regular_1200';

        if ($alloc && $alloc['status'] === 'consumed') {
            return ['tier' => $alloc['tier'], 'slot_number' => $alloc['slot_number'] ? (int)$alloc['slot_number'] : null];
        }

        if ($enabled && $consumed < $limit && (!$alloc || $alloc['tier'] === 'intro_500')) {
            $tier = 'intro_500';
            $maxSlot = (int)$db->query("SELECT COALESCE(MAX(slot_number), 0) FROM aiqc_promo_allocations WHERE tier = 'intro_500'")->fetchColumn();
            $slotNumber = $maxSlot + 1;
        }

        if ($alloc) {
            $db->prepare("UPDATE aiqc_promo_allocations SET tier = ?, slot_number = ?, purchase_id = ?, status = 'consumed' WHERE id = ?")
               ->execute([$tier, $slotNumber, $purchaseId, (int)$alloc['id']]);
        } else {
            $db->prepare("INSERT INTO aiqc_promo_allocations (slot_number, student_user_id, order_id, purchase_id, tier, status) VALUES (?, ?, ?, ?, ?, 'consumed')")
               ->execute([$slotNumber, $studentUserId, $orderId, $purchaseId, $tier]);
        }

        if ($slotNumber !== null && $slotNumber >= $limit) {
            $regInr = number_format(((int)$cfg['annual_regular_base_paise']) / 100, 2, '.', '');
            $db->prepare("UPDATE aiverse_courses SET fee = ? WHERE course_kind = 'aiqc_annual'")->execute([$regInr]);
        }
        self::invalidatePromoCache();

        return ['tier' => $tier, 'slot_number' => $slotNumber];
    }

    public static function uploadCourseBanner(PDO $db, int $courseId, int $adminId, array $file): string
    {
        self::ensureSchema($db);
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_file($file['tmp_name'])) {
            throw new InvalidArgumentException('Valid image upload is required.');
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > 5 * 1024 * 1024) {
            throw new InvalidArgumentException('Banner image must be between 1 byte and 5 MB.');
        }

        $cStmt = $db->prepare("SELECT id, banner_storage_path FROM aiverse_courses WHERE id = ? LIMIT 1");
        $cStmt->execute([$courseId]);
        $course = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (!$course) {
            throw new InvalidArgumentException('Course not found.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($file['tmp_name']);
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($allowed[$mime])) {
            throw new InvalidArgumentException('Only JPG, PNG, and WEBP banner images are allowed.');
        }

        $imgInfo = @getimagesize($file['tmp_name']);
        if (!$imgInfo || empty($imgInfo[0]) || empty($imgInfo[1])) {
            throw new InvalidArgumentException('Uploaded file is not a valid raster image.');
        }

        $head = (string)file_get_contents($file['tmp_name'], false, null, 0, 512);
        if (stripos($head, '<svg') !== false || stripos($head, '<?php') !== false || stripos($head, '<script') !== false) {
            throw new InvalidArgumentException('Potentially unsafe file content rejected.');
        }

        $ext = $allowed[$mime];
        $dir = Storage::privateRoot() . '/course_banners/' . $courseId;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Failed to create private banner storage directory.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $relPath = 'course_banners/' . $courseId . '/' . $name;
        $dest = Storage::privateRoot() . '/' . $relPath;
        if (!@move_uploaded_file($file['tmp_name'], $dest) && !@copy($file['tmp_name'], $dest)) {
            throw new \RuntimeException('Failed to store uploaded banner.');
        }
        @chmod($dest, 0640);

        $prev = $course['banner_storage_path'] ?? null;
        $db->prepare("UPDATE aiverse_courses SET banner_storage_path = ? WHERE id = ?")->execute([$relPath, $courseId]);
        $db->prepare("INSERT INTO course_banner_history (course_id, previous_banner_path, new_banner_path, action, admin_user_id) VALUES (?, ?, ?, ?, ?)")
           ->execute([$courseId, $prev ?: null, $relPath, $prev ? 'replace' : 'upload', $adminId]);

        if (!empty($prev) && $prev !== $relPath) {
            $oldFull = Storage::privateRoot() . '/' . ltrim((string)$prev, '/');
            if (is_file($oldFull)) {
                @unlink($oldFull);
            }
        }
        return $relPath;
    }

    public static function removeCourseBanner(PDO $db, int $courseId, int $adminId): void
    {
        self::ensureSchema($db);
        $cStmt = $db->prepare("SELECT id, banner_storage_path FROM aiverse_courses WHERE id = ? LIMIT 1");
        $cStmt->execute([$courseId]);
        $course = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (!$course) {
            throw new InvalidArgumentException('Course not found.');
        }
        $prev = $course['banner_storage_path'] ?? null;
        $db->prepare("UPDATE aiverse_courses SET banner_storage_path = NULL WHERE id = ?")->execute([$courseId]);
        $db->prepare("INSERT INTO course_banner_history (course_id, previous_banner_path, new_banner_path, action, admin_user_id) VALUES (?, ?, NULL, 'remove', ?)")
           ->execute([$courseId, $prev ?: null, $adminId]);

        if (!empty($prev)) {
            $oldFull = Storage::privateRoot() . '/' . ltrim((string)$prev, '/');
            if (is_file($oldFull)) {
                @unlink($oldFull);
            }
        }
    }

    public static function getBannerHistory(PDO $db, int $limit = 30): array
    {
        self::ensureSchema($db);
        $stmt = $db->prepare("
            SELECT h.*, c.title AS course_title, u.email AS admin_name
            FROM course_banner_history h
            LEFT JOIN aiverse_courses c ON c.id = h.course_id
            LEFT JOIN users u ON u.id = h.admin_user_id
            ORDER BY h.id DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getCourseBannerUrl(int $courseId, ?string $versionKey = null): string
    {
        $url = '/course-banner?course_id=' . $courseId;
        if ($versionKey !== null) {
            $url .= '&v=' . md5($versionKey !== '' ? $versionKey : 'def');
        }
        return $url;
    }
}
