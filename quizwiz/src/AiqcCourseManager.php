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

    private static bool $schemaReady = false;

    public static function ensureSchema(PDO $db): void
    {
        if (self::$schemaReady) {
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
        $cols = [
            'parent_course_id'     => "ALTER TABLE aiverse_courses ADD COLUMN parent_course_id INT(11) UNSIGNED NULL AFTER id, ADD INDEX idx_ac_parent (parent_course_id)",
            'course_kind'          => "ALTER TABLE aiverse_courses ADD COLUMN course_kind ENUM('regular','aiqc_annual','aiqc_monthly') NOT NULL DEFAULT 'regular' AFTER parent_course_id",
            'aiqc_month_number'    => "ALTER TABLE aiverse_courses ADD COLUMN aiqc_month_number TINYINT UNSIGNED NULL AFTER course_kind",
            'aiqc_upgrade_enabled' => "ALTER TABLE aiverse_courses ADD COLUMN aiqc_upgrade_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER aiqc_month_number",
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

        if (!$parent) {
            $ins = $db->prepare("
                INSERT INTO aiverse_courses
                    (school_id, parent_course_id, course_kind, aiqc_month_number, aiqc_upgrade_enabled, title, slug, tagline, category, level, duration, fee, apply_gst, active_from, active_until, badge, overview, status)
                VALUES (NULL, NULL, 'aiqc_annual', NULL, 1, ?, ?, ?, 'Quiz Championship', 'All Levels', '12 Months (Jan–Dec 2027)', 513.72, 1, '2027-01-01', '2027-12-31', 'Annual Package', ?, 'published')
            ");
            $ins->execute([
                'ALL INDIA QUIZ CHAMPIONSHIP 2027',
                self::PARENT_SLUG,
                'Complete 1-Year Annual Championship Package (All 12 Monthly Challengers)',
                'Includes all 12 Monthly Challenger courses (January–December 2027), official AIQC 2027 championship eligibility, daily & weekly quizzes, and national leaderboard rankings.',
            ]);
            $pStmt->execute([self::PARENT_SLUG]);
            $parent = $pStmt->fetch(PDO::FETCH_ASSOC);
        } elseif (($parent['course_kind'] ?? '') !== 'aiqc_annual') {
            $db->prepare("UPDATE aiverse_courses SET course_kind = 'aiqc_annual' WHERE id = ?")->execute([(int)$parent['id']]);
            $parent['course_kind'] = 'aiqc_annual';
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
            VALUES (NULL, ?, 'aiqc_monthly', ?, ?, ?, ?, 'Quiz Championship', 'All Levels', '1 Month', 99.00, 1, ?, ?, 'Monthly Challenger', ?, 'published')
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
                    $start, $end,
                    "Monthly Challenger event for {$mName} 2027. Included automatically in the Annual AIQC 2027 package or available as a single individual monthly Challenger.",
                ]);
                $cSel->execute([$slug]);
                $child = $cSel->fetch(PDO::FETCH_ASSOC);
            } elseif ((int)($child['parent_course_id'] ?? 0) !== $parentId || ($child['course_kind'] ?? '') !== 'aiqc_monthly') {
                $db->prepare("UPDATE aiverse_courses SET parent_course_id = ?, course_kind = 'aiqc_monthly', aiqc_month_number = ? WHERE id = ?")
                   ->execute([$parentId, $mNum, (int)$child['id']]);
                $child['parent_course_id'] = $parentId;
                $child['course_kind'] = 'aiqc_monthly';
                $child['aiqc_month_number'] = $mNum;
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
            $baseAmt = (float)($meta['amount'] ?? $course['fee'] ?? $finalAmount);
            $disc    = max(0.0, (float)($meta['discount'] ?? 0.0));
            $taxAmt  = max(0.0, (float)($meta['tax_amount'] ?? 0.0));
            $uuid    = Auth::uuid();
            $recNo   = (string)($meta['receipt_number'] ?? ('REC-IL-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $paymentId), -8))));

            $ins = $db->prepare("
                INSERT INTO course_purchases
                    (purchase_uuid, student_user_id, student_name, student_email, student_mobile, course_id, course_name, parent_course_id,
                     purchase_type, payment_source, external_order_id, gateway_reference, purchased_at,
                     amount, discount, tax_amount, final_amount, currency,
                     payment_status, verification_status, enrollment_status, verified_at, receipt_number)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'website', ?, ?, NOW(), ?, ?, ?, ?, 'INR', 'paid', 'auto_verified', 'active', NOW(), ?)
            ");
            $ins->execute([
                $uuid, $studentUserId, (string)$u['full_name'], (string)$u['email'], $u['phone'] ?: null,
                $courseId, (string)$course['title'], !empty($course['parent_course_id']) ? (int)$course['parent_course_id'] : null,
                $pType, $orderId, $paymentId, $baseAmt, $disc, $taxAmt, $finalAmount, $recNo,
            ]);
            $purchaseId = (int)$db->lastInsertId();

            $includedNames = self::activatePurchaseEnrollments($db, $purchaseId, $studentUserId, $course, $pType, null);

            $db->prepare("INSERT INTO course_purchase_history (purchase_id, actor_user_id, action, previous_value, new_value, reason) VALUES (?, ?, 'website_payment_verified', NULL, 'paid/active', ?)")
               ->execute([$purchaseId, $studentUserId, "Razorpay {$paymentId}"]);

            if ($ownTx) {
                $db->commit();
            }

            PurchaseReceipt::generatePdf($db, $purchaseId, $includedNames);
            PurchaseReceipt::sendEmailReceipt($db, $purchaseId, false, $includedNames);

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
            throw new InvalidArgumentException('Student, course, and Classplus transaction reference are required.');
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
                throw new \RuntimeException('Failed to store Classplus receipt document.');
            }
        }

        $db->beginTransaction();
        try {
            $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$studentId]);
            $dup = $db->prepare("SELECT id FROM course_purchases WHERE payment_source = 'classplus' AND external_order_id = ? LIMIT 1");
            $dup->execute([$extOrder]);
            if ($dup->fetchColumn()) {
                throw new InvalidArgumentException("Duplicate Classplus transaction reference: {$extOrder} already exists.");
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
               ->execute([$purchaseId, $adminId, $notes !== '' ? $notes : 'Classplus purchase recorded by admin']);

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
            $stmt = $db->prepare("SELECT * FROM course_purchases WHERE id = ? FOR UPDATE");
            $stmt->execute([$purchaseId]);
            $p = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                throw new InvalidArgumentException('Purchase record not found.');
            }
            $prev = "{$p['payment_status']}/{$p['verification_status']}/{$p['enrollment_status']}";

            $includedNames = [];
            if ($decision === 'verify') {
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
            }

            $db->prepare("INSERT INTO course_purchase_history (purchase_id, actor_user_id, action, previous_value, new_value, reason) VALUES (?, ?, 'status_updated', ?, ?, ?)")
               ->execute([$purchaseId, $adminId, $prev, "{$newStatus}/{$enrStatus}", $reason]);

            $db->commit();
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
}
