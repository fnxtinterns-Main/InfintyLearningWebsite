<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * AIQC 2027 Manual Purchase Verification, Official Entitlement & Championship Scoring Service.
 *
 * Business rule: AIQC and QuizWiz/Infinity Learning are separate entities.
 * Submitting an order ID or screenshot NEVER grants automatic championship eligibility;
 * an authorized administrator must manually verify and approve each purchase.
 */
final class AiqcVerification
{
    public const CHAMPIONSHIP_CODE = 'AIQC_2027';

    public const STATUSES = [
        'not_submitted'            => ['label' => 'Not Submitted',               'bg' => '#F3F4F6', 'text' => '#374151'],
        'pending_review'           => ['label' => 'Pending Review',              'bg' => '#FEF3C7', 'text' => '#92400E'],
        'under_review'             => ['label' => 'Under Review',                'bg' => '#DBEAFE', 'text' => '#1E40AF'],
        'additional_info_required' => ['label' => 'Additional Info Required',    'bg' => '#FFEDD5', 'text' => '#9A3412'],
        'approved'                 => ['label' => 'Approved (Official Eligible)','bg' => '#D1FAE5', 'text' => '#065F46'],
        'rejected'                 => ['label' => 'Rejected',                    'bg' => '#FEE2E2', 'text' => '#991B1B'],
        'suspended'                => ['label' => 'Suspended',                   'bg' => '#FCE7F3', 'text' => '#9D174D'],
    ];

    private const ALLOWED_MIME = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'pdf'  => 'application/pdf',
    ];
    private const MAX_UPLOAD_BYTES = 10485760; // 10 MB

    private static bool $tablesReady = false;

    public static function ensureTables(PDO $db): void
    {
        if (self::$tablesReady) {
            return;
        }
        $sqlPath = dirname(__DIR__, 2) . '/shared/database/migrations/20261231_aiqc_verification.sql';
        if (is_file($sqlPath)) {
            $sql = (string)preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($sqlPath));
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
                if ($stmt !== '') {
                    $db->exec($stmt);
                }
            }
        }
        self::$tablesReady = true;
    }

    public static function getScoringConfig(): array
    {
        return [
            'championship_code' => self::CHAMPIONSHIP_CODE,
            'correct_points'    => 4,
            'wrong_points'      => -1,
            'unanswered_points' => 0,
            'floor_zero'        => true,
        ];
    }

    public static function calculateQuizScore(int $correct, int $wrong, int $unanswered, ?array $config = null): array
    {
        $cfg   = array_merge(self::getScoringConfig(), $config ?? []);
        $c     = max(0, $correct);
        $w     = max(0, $wrong);
        $u     = max(0, $unanswered);
        $total = $c + $w + $u;

        $rawPoints = ($c * (int)$cfg['correct_points'])
                   + ($w * (int)$cfg['wrong_points'])
                   + ($u * (int)$cfg['unanswered_points']);
        $points = !empty($cfg['floor_zero']) ? max(0, $rawPoints) : $rawPoints;
        $acc    = $total > 0 ? round(($c * 100.0) / $total, 2) : 0.00;

        return [
            'correct'      => $c,
            'wrong'        => $w,
            'unanswered'   => $u,
            'points'       => $points,
            'accuracy_pct' => $acc,
        ];
    }

    public static function statusMeta(string $status): array
    {
        return self::STATUSES[$status] ?? self::STATUSES['not_submitted'];
    }

    public static function validateUploadedFile(array $file): array
    {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Please upload a valid purchase receipt or screenshot (JPG, JPEG, PNG, or PDF).');
        }
        $tmp  = (string)($file['tmp_name'] ?? '');
        $name = (string)($file['name'] ?? '');
        $size = (int)($file['size'] ?? 0);
        if ($tmp === '' || !is_file($tmp)) {
            throw new InvalidArgumentException('Uploaded file could not be read.');
        }
        if ($size <= 0 || $size > self::MAX_UPLOAD_BYTES) {
            throw new InvalidArgumentException('Document size must be between 1 byte and 10 MB.');
        }
        $ext = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED_MIME[$ext])) {
            throw new InvalidArgumentException('Only JPG, JPEG, PNG, and PDF files are allowed.');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = strtolower((string)$finfo->file($tmp));
        $allowedMimes = ['image/jpeg', 'image/png', 'application/pdf'];
        if (!in_array($mime, $allowedMimes, true)) {
            throw new InvalidArgumentException('Invalid file content type detected. Upload JPG, PNG, or PDF only.');
        }
        if (str_contains($name, '..') || str_contains($name, "\0")) {
            throw new InvalidArgumentException('Invalid filename.');
        }
        return ['ext' => $ext, 'mime' => $mime, 'size' => $size, 'name' => basename($name), 'tmp' => $tmp];
    }

    /**
     * Student submits or updates/resubmits their AIQC 2027 purchase verification.
     * Never grants automatic approval or entitlement.
     */
    public static function submitVerification(PDO $db, int $studentUserId, ?int $schoolId, array $input, ?array $uploadedFile = null): array
    {
        self::ensureTables($db);

        $fullName  = trim((string)($input['full_name'] ?? ''));
        $regId     = strtoupper(trim((string)($input['aiqc_registration_id'] ?? '')));
        $orderRef  = strtoupper(trim((string)($input['order_reference'] ?? '')));
        $pDate     = trim((string)($input['purchase_date'] ?? ''));
        $email     = trim((string)($input['aiqc_email'] ?? ''));
        $mobile    = trim((string)($input['aiqc_mobile'] ?? ''));
        $remarks   = trim((string)($input['remarks'] ?? ''));

        if ($fullName === '' || mb_strlen($fullName) < 2) {
            throw new InvalidArgumentException('Full name used during AIQC registration is required.');
        }
        if ($regId === '' || !preg_match('/^[A-Z0-9\-_\/]{4,80}$/', $regId)) {
            throw new InvalidArgumentException('Valid AIQC Registration ID is required (4–80 alphanumeric characters).');
        }
        if ($orderRef === '' || !preg_match('/^[A-Z0-9\-_\/]{4,100}$/', $orderRef)) {
            throw new InvalidArgumentException('Valid Purchase/Order Reference is required (4–100 alphanumeric characters).');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pDate) || !strtotime($pDate)) {
            throw new InvalidArgumentException('Valid purchase date (YYYY-MM-DD) is required.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('AIQC registered email is invalid.');
        }
        if ($mobile !== '' && !preg_match('/^[0-9+\-\s]{7,20}$/', $mobile)) {
            throw new InvalidArgumentException('AIQC registered mobile number is invalid.');
        }

        $hasUpload = $uploadedFile !== null && (int)($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $validatedFile = $hasUpload ? self::validateUploadedFile($uploadedFile) : null;

        $db->beginTransaction();
        try {
            $exStmt = $db->prepare("SELECT * FROM aiqc_verifications WHERE student_user_id = ? FOR UPDATE");
            $exStmt->execute([$studentUserId]);
            $existing = $exStmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                $curStatus = (string)$existing['status'];
                if ($curStatus === 'approved') {
                    throw new InvalidArgumentException('Your AIQC 2027 verification is already approved.');
                }
                if ($curStatus === 'suspended') {
                    throw new InvalidArgumentException('Your AIQC 2027 participation is currently suspended. Contact an administrator.');
                }
                if (!in_array($curStatus, ['pending_review', 'additional_info_required', 'rejected'], true)) {
                    throw new InvalidArgumentException('Your submission is currently under review and cannot be edited.');
                }
            } elseif (!$validatedFile) {
                throw new InvalidArgumentException('Please upload your AIQC purchase receipt or screenshot (JPG, JPEG, PNG, or PDF).');
            }

            // Prevent duplicate purchase/registration ID across different QuizWiz accounts
            $dupStmt = $db->prepare("
                SELECT id, student_user_id FROM aiqc_verifications
                WHERE (order_reference = ? OR aiqc_registration_id = ?) AND student_user_id != ?
                LIMIT 1
            ");
            $dupStmt->execute([$orderRef, $regId, $studentUserId]);
            if ($dupStmt->fetch()) {
                throw new InvalidArgumentException('This AIQC Registration ID or Order Reference is already associated with another QuizWiz account.');
            }

            $dupEnt = $db->prepare("
                SELECT id FROM aiqc_entitlements
                WHERE (order_reference = ? OR aiqc_registration_id = ?) AND student_user_id != ?
                LIMIT 1
            ");
            $dupEnt->execute([$orderRef, $regId, $studentUserId]);
            if ($dupEnt->fetch()) {
                throw new InvalidArgumentException('This AIQC purchase has already been used to activate another account.');
            }

            $fromStatus = $existing ? (string)$existing['status'] : null;
            $toStatus   = 'pending_review';

            if ($existing) {
                $verId = (int)$existing['id'];
                $upd = $db->prepare("
                    UPDATE aiqc_verifications
                    SET school_id = ?, full_name = ?, aiqc_registration_id = ?, order_reference = ?,
                        purchase_date = ?, aiqc_email = ?, aiqc_mobile = ?, remarks = ?,
                        status = 'pending_review', decision_reason = NULL
                    WHERE id = ?
                ");
                $upd->execute([
                    $schoolId ?: null, $fullName, $regId, $orderRef, $pDate,
                    $email !== '' ? $email : null, $mobile !== '' ? $mobile : null,
                    $remarks !== '' ? $remarks : null, $verId,
                ]);
            } else {
                $ins = $db->prepare("
                    INSERT INTO aiqc_verifications
                        (student_user_id, school_id, full_name, aiqc_registration_id, order_reference, purchase_date, aiqc_email, aiqc_mobile, remarks, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending_review')
                ");
                $ins->execute([
                    $studentUserId, $schoolId ?: null, $fullName, $regId, $orderRef, $pDate,
                    $email !== '' ? $email : null, $mobile !== '' ? $mobile : null,
                    $remarks !== '' ? $remarks : null,
                ]);
                $verId = (int)$db->lastInsertId();
            }

            if ($validatedFile) {
                $uniqueName = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $validatedFile['ext'];
                $relPath = Storage::putPrivate('aiqc_2027/' . $studentUserId, $validatedFile['tmp'], $uniqueName);
                if (!$relPath) {
                    throw new \RuntimeException('Failed to store uploaded verification document securely.');
                }
                $docIns = $db->prepare("
                    INSERT INTO aiqc_verification_documents
                        (verification_id, student_user_id, storage_path, original_name, mime_type, file_size)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $docIns->execute([
                    $verId, $studentUserId, $relPath, $validatedFile['name'],
                    $validatedFile['mime'], $validatedFile['size'],
                ]);
            }

            $histNote = $existing ? 'Student updated/resubmitted purchase verification details.' : 'Student submitted initial AIQC purchase verification.';
            $db->prepare("
                INSERT INTO aiqc_verification_history (verification_id, actor_user_id, actor_role, from_status, to_status, notes)
                VALUES (?, ?, 'student', ?, ?, ?)
            ")->execute([$verId, $studentUserId, $fromStatus, $toStatus, $histNote]);

            $db->commit();

            self::notifyOnce(
                $db,
                $studentUserId,
                'aiqc_verification_received',
                'AIQC 2027 Verification Received',
                'Your AIQC purchase verification request (' . $orderRef . ') has been received and is pending manual administrator review.',
                '/all-india-quiz-championship-2027/verify-purchase'
            );

            return self::getVerificationDetail($db, $verId) ?? [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function getStudentVerification(PDO $db, int $studentUserId): ?array
    {
        self::ensureTables($db);
        $stmt = $db->prepare("SELECT id FROM aiqc_verifications WHERE student_user_id = ? LIMIT 1");
        $stmt->execute([$studentUserId]);
        $id = $stmt->fetchColumn();
        return $id ? self::getVerificationDetail($db, (int)$id) : null;
    }

    public static function getVerificationDetail(PDO $db, int $verificationId): ?array
    {
        self::ensureTables($db);
        $stmt = $db->prepare("
            SELECT v.*, u.email AS quizwiz_email, u.phone AS quizwiz_phone, u.role AS user_role,
                   COALESCE(NULLIF(st.full_name, ''), u.email) AS quizwiz_name,
                   COALESCE(sc.name, 'Independent / QuizWiz') AS school_name
            FROM aiqc_verifications v
            JOIN users u ON u.id = v.student_user_id
            LEFT JOIN students st ON st.user_id = u.id
            LEFT JOIN schools sc ON sc.id = v.school_id
            WHERE v.id = ?
            LIMIT 1
        ");
        $stmt->execute([$verificationId]);
        $ver = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ver) {
            return null;
        }

        $dStmt = $db->prepare("SELECT * FROM aiqc_verification_documents WHERE verification_id = ? ORDER BY id DESC");
        $dStmt->execute([$verificationId]);
        $docs = $dStmt->fetchAll(PDO::FETCH_ASSOC);

        $hStmt = $db->prepare("
            SELECT h.*, u.email AS actor_email
            FROM aiqc_verification_history h
            LEFT JOIN users u ON u.id = h.actor_user_id
            WHERE h.verification_id = ?
            ORDER BY h.id DESC
        ");
        $hStmt->execute([$verificationId]);
        $history = $hStmt->fetchAll(PDO::FETCH_ASSOC);

        $aStmt = $db->prepare("
            SELECT ra.*, u.email AS admin_email
            FROM aiqc_review_actions ra
            LEFT JOIN users u ON u.id = ra.admin_user_id
            WHERE ra.verification_id = ?
            ORDER BY ra.id DESC
        ");
        $aStmt->execute([$verificationId]);
        $actions = $aStmt->fetchAll(PDO::FETCH_ASSOC);

        $eStmt = $db->prepare("SELECT * FROM aiqc_entitlements WHERE verification_id = ? AND championship_code = ? LIMIT 1");
        $eStmt->execute([$verificationId, self::CHAMPIONSHIP_CODE]);
        $entitlement = $eStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        return [
            'verification' => $ver,
            'documents'    => $docs,
            'history'      => $history,
            'actions'      => $actions,
            'entitlement'  => $entitlement,
        ];
    }

    public static function listVerifications(PDO $db, ?string $statusFilter = null, ?string $search = null): array
    {
        self::ensureTables($db);
        $sql = "
            SELECT v.*, u.email AS quizwiz_email, COALESCE(NULLIF(st.full_name, ''), u.email) AS quizwiz_name,
                   (SELECT COUNT(*) FROM aiqc_verification_documents d WHERE d.verification_id = v.id) AS doc_count,
                   e.status AS entitlement_status
            FROM aiqc_verifications v
            JOIN users u ON u.id = v.student_user_id
            LEFT JOIN students st ON st.user_id = u.id
            LEFT JOIN aiqc_entitlements e ON e.verification_id = v.id AND e.championship_code = ?
            WHERE 1=1
        ";
        $params = [self::CHAMPIONSHIP_CODE];
        $allowedStatuses = ['pending_review', 'under_review', 'additional_info_required', 'approved', 'rejected', 'suspended'];
        if ($statusFilter && in_array($statusFilter, $allowedStatuses, true)) {
            $sql .= " AND v.status = ?";
            $params[] = $statusFilter;
        }
        $q = trim((string)$search);
        if ($q !== '') {
            $like = '%' . $q . '%';
            $sql .= " AND (v.full_name LIKE ? OR v.aiqc_registration_id LIKE ? OR v.order_reference LIKE ? OR u.email LIKE ?)";
            array_push($params, $like, $like, $like, $like);
        }
        $sql .= " ORDER BY FIELD(v.status, 'pending_review', 'under_review', 'additional_info_required', 'approved', 'suspended', 'rejected'), v.updated_at DESC LIMIT 200";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Manual administrator review actions with strict transaction safety,
     * self-approval prevention, duplicate purchase protection, and append-only audit logs.
     */
    public static function reviewAction(PDO $db, int $verificationId, int $adminUserId, string $action, array $opts = []): array
    {
        self::ensureTables($db);
        $validActions = ['mark_under_review', 'request_info', 'approve', 'reject', 'suspend', 'reinstate'];
        if (!in_array($action, $validActions, true)) {
            throw new InvalidArgumentException('Unsupported review action.');
        }

        $reason = trim((string)($opts['reason'] ?? ''));
        $source = trim((string)($opts['verification_source'] ?? ''));
        $ip     = trim((string)($opts['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? '')));

        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT * FROM aiqc_verifications WHERE id = ? FOR UPDATE");
            $stmt->execute([$verificationId]);
            $ver = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ver) {
                throw new InvalidArgumentException('Verification request not found.');
            }
            $studentUserId = (int)$ver['student_user_id'];
            if ($studentUserId === $adminUserId) {
                throw new InvalidArgumentException('Administrators cannot review or approve their own verification request.');
            }

            $fromStatus = (string)$ver['status'];
            $toStatus   = $fromStatus;
            $notifType  = '';
            $notifTitle = '';
            $notifBody  = '';

            if ($action === 'mark_under_review') {
                if ($fromStatus === 'approved') {
                    throw new InvalidArgumentException('Approved verifications cannot be moved back to review; use suspend or reject.');
                }
                $toStatus   = 'under_review';
                $notifType  = 'aiqc_under_review';
                $notifTitle = 'AIQC 2027 Verification Under Review';
                $notifBody  = 'An administrator is currently reviewing your AIQC purchase verification (' . $ver['order_reference'] . ').';
                $db->prepare("UPDATE aiqc_verifications SET status = 'under_review', reviewed_by = ?, reviewed_at = NOW(), admin_notes = ? WHERE id = ?")
                   ->execute([$adminUserId, $reason !== '' ? $reason : $ver['admin_notes'], $verificationId]);
            } elseif ($action === 'request_info') {
                if ($fromStatus === 'approved') {
                    throw new InvalidArgumentException('Approved verifications cannot be moved back to additional info required; use suspend or reject.');
                }
                if ($reason === '') {
                    throw new InvalidArgumentException('Please specify what additional information or document is required.');
                }
                $toStatus   = 'additional_info_required';
                $notifType  = 'aiqc_info_required';
                $notifTitle = 'AIQC 2027 Verification: Action Required';
                $notifBody  = 'Additional information requested: ' . $reason;
                $db->prepare("UPDATE aiqc_verifications SET status = 'additional_info_required', decision_reason = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                   ->execute([$reason, $adminUserId, $verificationId]);
            } elseif ($action === 'approve') {
                if ($fromStatus === 'suspended') {
                    throw new InvalidArgumentException('Suspended verifications must be reinstated using the reinstate action.');
                }
                if ($fromStatus === 'approved') {
                    throw new InvalidArgumentException('This verification request is already approved.');
                }
                if (empty($opts['confirm_verified'])) {
                    throw new InvalidArgumentException('Explicit confirmation that the purchase was independently verified is required before approval.');
                }
                if ($source === '') {
                    throw new InvalidArgumentException('Please record the AIQC verification source/reference used to confirm this purchase.');
                }

                // Verify QuizWiz student account exists and is active
                $uStmt = $db->prepare("SELECT id, status FROM users WHERE id = ? LIMIT 1");
                $uStmt->execute([$studentUserId]);
                $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                if (!$uRow || ($uRow['status'] ?? '') !== 'active') {
                    throw new InvalidArgumentException('QuizWiz student account is not active and cannot be granted entitlement.');
                }

                // Check duplicate purchase/registration across any existing entitlement
                $dupEnt = $db->prepare("
                    SELECT id, student_user_id FROM aiqc_entitlements
                    WHERE championship_code = ? AND (order_reference = ? OR aiqc_registration_id = ?) AND student_user_id != ?
                    LIMIT 1
                ");
                $dupEnt->execute([self::CHAMPIONSHIP_CODE, $ver['order_reference'], $ver['aiqc_registration_id'], $studentUserId]);
                if ($dupEnt->fetch()) {
                    throw new InvalidArgumentException('Duplicate purchase detected: this AIQC order or registration ID already activated another account.');
                }

                // Create or ensure single official entitlement for this student
                $existingEntStmt = $db->prepare("SELECT * FROM aiqc_entitlements WHERE student_user_id = ? AND championship_code = ? FOR UPDATE");
                $existingEntStmt->execute([$studentUserId, self::CHAMPIONSHIP_CODE]);
                $existingEnt = $existingEntStmt->fetch(PDO::FETCH_ASSOC);
                if ($existingEnt) {
                    if ($existingEnt['status'] === 'active') {
                        throw new InvalidArgumentException('An active AIQC 2027 entitlement already exists for this student.');
                    }
                    $entId = (int)$existingEnt['id'];
                    $db->prepare("UPDATE aiqc_entitlements SET status = 'active', verification_id = ?, activated_by = ?, activated_at = NOW() WHERE id = ?")
                       ->execute([$verificationId, $adminUserId, $entId]);
                    $db->prepare("INSERT INTO aiqc_entitlement_history (entitlement_id, actor_user_id, from_status, to_status, reason) VALUES (?, ?, ?, 'active', ?)")
                       ->execute([$entId, $adminUserId, $existingEnt['status'], $source]);
                } else {
                    $db->prepare("
                        INSERT INTO aiqc_entitlements
                            (student_user_id, verification_id, championship_code, order_reference, aiqc_registration_id, status, activated_by, activated_at)
                        VALUES (?, ?, ?, ?, ?, 'active', ?, NOW())
                    ")->execute([
                        $studentUserId, $verificationId, self::CHAMPIONSHIP_CODE,
                        $ver['order_reference'], $ver['aiqc_registration_id'], $adminUserId,
                    ]);
                    $entId = (int)$db->lastInsertId();
                    $db->prepare("INSERT INTO aiqc_entitlement_history (entitlement_id, actor_user_id, from_status, to_status, reason) VALUES (?, ?, NULL, 'active', ?)")
                       ->execute([$entId, $adminUserId, $source]);
                }

                $toStatus   = 'approved';
                $notifType  = 'aiqc_approved';
                $notifTitle = 'AIQC 2027 Official Championship Access Approved';
                $notifBody  = 'Your AIQC 2027 purchase (' . $ver['order_reference'] . ') is verified! Your daily and weekly quiz scores now count toward official championship rankings.';
                $db->prepare("
                    UPDATE aiqc_verifications
                    SET status = 'approved', decision_reason = ?, reviewed_by = ?, reviewed_at = NOW(), approved_by = ?, approved_at = NOW()
                    WHERE id = ?
                ")->execute([$reason !== '' ? $reason : $source, $adminUserId, $adminUserId, $verificationId]);
            } elseif ($action === 'reject') {
                if ($reason === '') {
                    throw new InvalidArgumentException('A rejection reason is required.');
                }
                $toStatus   = 'rejected';
                $notifType  = 'aiqc_rejected';
                $notifTitle = 'AIQC 2027 Verification Rejected';
                $notifBody  = 'Your AIQC 2027 verification was rejected: ' . $reason . ' You may still play QuizWiz daily and weekly quizzes in practice mode.';
                $db->prepare("UPDATE aiqc_verifications SET status = 'rejected', decision_reason = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                   ->execute([$reason, $adminUserId, $verificationId]);

                if ($fromStatus === 'approved') {
                    $entStmt = $db->prepare("SELECT id, status FROM aiqc_entitlements WHERE student_user_id = ? AND championship_code = ? FOR UPDATE");
                    $entStmt->execute([$studentUserId, self::CHAMPIONSHIP_CODE]);
                    if ($ent = $entStmt->fetch(PDO::FETCH_ASSOC)) {
                        $db->prepare("UPDATE aiqc_entitlements SET status = 'revoked' WHERE id = ?")->execute([(int)$ent['id']]);
                        $db->prepare("INSERT INTO aiqc_entitlement_history (entitlement_id, actor_user_id, from_status, to_status, reason) VALUES (?, ?, ?, 'revoked', ?)")
                           ->execute([(int)$ent['id'], $adminUserId, (string)$ent['status'], 'Verification rejected: ' . $reason]);
                    }
                }
            } elseif ($action === 'suspend') {
                if ($reason === '') {
                    throw new InvalidArgumentException('A suspension reason is required.');
                }
                $toStatus   = 'suspended';
                $notifType  = 'aiqc_suspended';
                $notifTitle = 'AIQC 2027 Championship Access Suspended';
                $notifBody  = 'Your official AIQC 2027 championship eligibility has been suspended: ' . $reason;
                $db->prepare("UPDATE aiqc_verifications SET status = 'suspended', decision_reason = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                   ->execute([$reason, $adminUserId, $verificationId]);

                $entStmt = $db->prepare("SELECT id, status FROM aiqc_entitlements WHERE student_user_id = ? AND championship_code = ? FOR UPDATE");
                $entStmt->execute([$studentUserId, self::CHAMPIONSHIP_CODE]);
                if ($ent = $entStmt->fetch(PDO::FETCH_ASSOC)) {
                    $db->prepare("UPDATE aiqc_entitlements SET status = 'suspended' WHERE id = ?")->execute([(int)$ent['id']]);
                    $db->prepare("INSERT INTO aiqc_entitlement_history (entitlement_id, actor_user_id, from_status, to_status, reason) VALUES (?, ?, ?, 'suspended', ?)")
                       ->execute([(int)$ent['id'], $adminUserId, $ent['status'], $reason]);
                }
            } elseif ($action === 'reinstate') {
                if ($reason === '') {
                    $reason = 'Reinstated by administrator.';
                }
                $entStmt = $db->prepare("SELECT id, status FROM aiqc_entitlements WHERE student_user_id = ? AND championship_code = ? FOR UPDATE");
                $entStmt->execute([$studentUserId, self::CHAMPIONSHIP_CODE]);
                $ent = $entStmt->fetch(PDO::FETCH_ASSOC);
                if (!$ent) {
                    throw new InvalidArgumentException('Cannot reinstate: no prior AIQC 2027 entitlement exists. Use Approve instead.');
                }
                $toStatus   = 'approved';
                $notifType  = 'aiqc_reinstated';
                $notifTitle = 'AIQC 2027 Championship Access Reinstated';
                $notifBody  = 'Your official AIQC 2027 championship eligibility has been reinstated.';
                $db->prepare("UPDATE aiqc_verifications SET status = 'approved', decision_reason = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                   ->execute([$reason, $adminUserId, $verificationId]);
                $db->prepare("UPDATE aiqc_entitlements SET status = 'active' WHERE id = ?")->execute([(int)$ent['id']]);
                $db->prepare("INSERT INTO aiqc_entitlement_history (entitlement_id, actor_user_id, from_status, to_status, reason) VALUES (?, ?, ?, 'active', ?)")
                   ->execute([(int)$ent['id'], $adminUserId, $ent['status'], $reason]);
            }

            // Append-only verification status history & admin review action log
            $db->prepare("
                INSERT INTO aiqc_verification_history (verification_id, actor_user_id, actor_role, from_status, to_status, notes)
                VALUES (?, ?, 'admin', ?, ?, ?)
            ")->execute([$verificationId, $adminUserId, $fromStatus, $toStatus, $reason !== '' ? $reason : $source]);

            $db->prepare("
                INSERT INTO aiqc_review_actions (verification_id, admin_user_id, action, reason, verification_source, ip_address)
                VALUES (?, ?, ?, ?, ?, ?)
            ")->execute([$verificationId, $adminUserId, $action, $reason !== '' ? $reason : null, $source !== '' ? $source : null, $ip !== '' ? $ip : null]);

            $db->commit();

            if ($notifType !== '') {
                self::notifyOnce(
                    $db,
                    $studentUserId,
                    $notifType,
                    $notifTitle,
                    $notifBody,
                    '/all-india-quiz-championship-2027/verify-purchase'
                );
            }

            return self::getVerificationDetail($db, $verificationId) ?? [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function getActiveEntitlement(PDO $db, int $studentUserId): ?array
    {
        self::ensureTables($db);
        $stmt = $db->prepare("
            SELECT e.*, v.status AS verification_status
            FROM aiqc_entitlements e
            JOIN aiqc_verifications v ON v.id = e.verification_id
            WHERE e.student_user_id = ? AND e.championship_code = ? AND e.status = 'active' AND v.status = 'approved'
            LIMIT 1
        ");
        $stmt->execute([$studentUserId, self::CHAMPIONSHIP_CODE]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Record a Daily or Weekly quiz attempt.
     * General / pending / rejected / suspended participants can play for free,
     * but ONLY manually approved active AIQC 2027 entitlement holders earn official points.
     */
    public static function recordChampionshipAttempt(
        PDO $db,
        int $studentUserId,
        string $quizMode,
        string $periodKey,
        int $correct,
        int $wrong,
        int $unanswered,
        ?array $config = null
    ): array {
        self::ensureTables($db);
        if (!in_array($quizMode, ['daily', 'weekly'], true)) {
            throw new InvalidArgumentException('Invalid quiz mode.');
        }
        $calc = self::calculateQuizScore($correct, $wrong, $unanswered, $config);

        $db->beginTransaction();
        try {
            // Re-verify active entitlement inside the scoring transaction
            $entStmt = $db->prepare("
                SELECT e.id
                FROM aiqc_entitlements e
                JOIN aiqc_verifications v ON v.id = e.verification_id
                WHERE e.student_user_id = ? AND e.championship_code = ? AND e.status = 'active' AND v.status = 'approved'
                LIMIT 1
                FOR UPDATE
            ");
            $entStmt->execute([$studentUserId, self::CHAMPIONSHIP_CODE]);
            $entId = $entStmt->fetchColumn();

            if (!$entId) {
                $db->commit();
                return [
                    'eligible'          => false,
                    'official_recorded' => false,
                    'duplicate_period'  => false,
                    'points_awarded'    => 0,
                    'practice_points'   => $calc['points'],
                    'accuracy_pct'      => $calc['accuracy_pct'],
                    'message'           => 'Practice score recorded locally. Verify and obtain manual AIQC 2027 approval to earn official championship points.',
                ];
            }

            // Enforce 1 daily attempt per day / 1 weekly attempt per week for official scoring
            $dupStmt = $db->prepare("
                SELECT id FROM aiqc_championship_scores
                WHERE student_user_id = ? AND championship_code = ? AND quiz_mode = ? AND period_key = ?
                LIMIT 1
            ");
            $dupStmt->execute([$studentUserId, self::CHAMPIONSHIP_CODE, $quizMode, $periodKey]);
            if ($dupStmt->fetchColumn()) {
                $db->commit();
                return [
                    'eligible'          => true,
                    'official_recorded' => false,
                    'duplicate_period'  => true,
                    'points_awarded'    => 0,
                    'practice_points'   => $calc['points'],
                    'accuracy_pct'      => $calc['accuracy_pct'],
                    'message'           => 'You have already earned official championship points for this ' . $quizMode . ' period (' . $periodKey . '). Extra plays count as practice only.',
                ];
            }

            $ins = $db->prepare("
                INSERT INTO aiqc_championship_scores
                    (student_user_id, entitlement_id, championship_code, quiz_mode, period_key, correct_count, wrong_count, unanswered_count, points_awarded, accuracy_pct)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([
                $studentUserId, (int)$entId, self::CHAMPIONSHIP_CODE, $quizMode, $periodKey,
                $calc['correct'], $calc['wrong'], $calc['unanswered'], $calc['points'], $calc['accuracy_pct'],
            ]);
            $db->commit();

            return [
                'eligible'          => true,
                'official_recorded' => true,
                'duplicate_period'  => false,
                'points_awarded'    => $calc['points'],
                'practice_points'   => $calc['points'],
                'accuracy_pct'      => $calc['accuracy_pct'],
                'message'           => 'Official AIQC 2027 Championship score recorded: +' . $calc['points'] . ' points (' . $calc['accuracy_pct'] . '% accuracy).',
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function getOfficialLeaderboard(PDO $db, int $limit = 50): array
    {
        self::ensureTables($db);
        $stmt = $db->prepare("
            SELECT e.student_user_id,
                   COALESCE(NULLIF(st.full_name, ''), v.full_name, u.email) AS student_name,
                   COALESCE(sc.name, 'Independent') AS school_name,
                   COUNT(s.id) AS total_quizzes,
                   COALESCE(SUM(s.points_awarded), 0) AS total_points,
                   COALESCE(ROUND(SUM(s.correct_count) * 100.0 / NULLIF(SUM(s.correct_count + s.wrong_count + s.unanswered_count), 0), 2), 0.00) AS overall_accuracy
            FROM aiqc_entitlements e
            JOIN aiqc_verifications v ON v.id = e.verification_id
            JOIN users u ON u.id = e.student_user_id
            LEFT JOIN students st ON st.user_id = u.id
            LEFT JOIN schools sc ON sc.id = u.school_id
            LEFT JOIN aiqc_championship_scores s ON s.student_user_id = e.student_user_id AND s.championship_code = e.championship_code
            WHERE e.championship_code = ? AND e.status = 'active' AND v.status = 'approved'
            GROUP BY e.student_user_id, student_name, school_name
            ORDER BY total_points DESC, overall_accuracy DESC, total_quizzes DESC, e.id ASC
            LIMIT ?
        ");
        $stmt->bindValue(1, self::CHAMPIONSHIP_CODE, PDO::PARAM_STR);
        $stmt->bindValue(2, max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getStudentChampionshipSummary(PDO $db, int $studentUserId): array
    {
        self::ensureTables($db);
        $ent = self::getActiveEntitlement($db, $studentUserId);
        $st = $db->prepare("
            SELECT COUNT(*) AS attempts,
                   COALESCE(SUM(points_awarded), 0) AS total_points,
                   COALESCE(ROUND(SUM(correct_count) * 100.0 / NULLIF(SUM(correct_count + wrong_count + unanswered_count), 0), 2), 0.00) AS overall_accuracy
            FROM aiqc_championship_scores
            WHERE student_user_id = ? AND championship_code = ?
        ");
        $st->execute([$studentUserId, self::CHAMPIONSHIP_CODE]);
        $stats = $st->fetch(PDO::FETCH_ASSOC) ?: ['attempts' => 0, 'total_points' => 0, 'overall_accuracy' => 0];
        return [
            'eligible'         => $ent !== null,
            'entitlement'      => $ent,
            'attempts'         => (int)$stats['attempts'],
            'total_points'     => (int)$stats['total_points'],
            'overall_accuracy' => (float)$stats['overall_accuracy'],
        ];
    }

    private static function notifyOnce(PDO $db, int $userId, string $type, string $title, string $body, string $link): void
    {
        try {
            $dup = $db->prepare("
                SELECT id FROM notifications
                WHERE user_id = ? AND type = ? AND title = ? AND body = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)
                LIMIT 1
            ");
            $dup->execute([$userId, $type, $title, $body]);
            if ($dup->fetchColumn()) {
                return;
            }
            Notification::push($userId, $type, $title, $body, $link);
        } catch (\Throwable $e) {
            error_log('AiqcVerification notifyOnce error: ' . $e->getMessage());
        }
    }
}
