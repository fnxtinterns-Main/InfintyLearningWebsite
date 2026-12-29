<?php
use App\Helper;
use App\Database;
use App\Audit;
use App\Auth;
use App\Session;

$pageTitle = 'Data Principal Rights & Nomination Portal (DPDP Act 2023) — Infinity Learning';

$msg = '';
$error = '';
$user = Auth::user();

// Self-service authenticated DPDP Export (JSON / ZIP) & Erasure
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['dpdp_action'] ?? '', ['export_data', 'erase_account'], true)) {
    if (!$user) {
        http_response_code(401);
        $error = 'Please log in to export or erase your own account data.';
    } elseif (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        http_response_code(403);
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        $uid = (int)$user['id'];
        $db = Database::connect();

        if (($_POST['dpdp_action'] ?? '') === 'export_data') {
            $safeUser = $user;
            unset($safeUser['password_hash'], $safeUser['password_salt']);

            $fetchRows = static function (string $sql, array $params) use ($db): array {
                try {
                    $st = $db->prepare($sql);
                    $st->execute($params);
                    return $st->fetchAll() ?: [];
                } catch (\Throwable $e) {
                    return [];
                }
            };

            $bundle = [
                'exported_at_utc'  => gmdate('c'),
                'account'          => $safeUser,
                'student_profile'  => $fetchRows("SELECT * FROM students WHERE user_id = ?", [$uid]),
                'teacher_profile'  => $fetchRows("SELECT * FROM teachers WHERE user_id = ?", [$uid]),
                'enrollments'      => $fetchRows("SELECT * FROM aiverse_enrollments WHERE student_user_id = ?", [$uid]),
                'assessments'      => $fetchRows("SELECT id, assessment_id, score_obtained, status, submitted_at FROM assessment_submissions WHERE student_user_id = ?", [$uid]),
                'certificates'     => $fetchRows("SELECT id, title, issued_at FROM certificates WHERE student_user_id = ?", [$uid]),
                'privacy_requests' => $fetchRows("SELECT id, request_type, status, created_at FROM privacy_requests WHERE user_id = ?", [$uid]),
            ];
            $json = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            Audit::log('dpdp.self_export', 'user', $uid);

            if (class_exists('ZipArchive')) {
                $tmpZip = tempnam(sys_get_temp_dir(), 'dpdp_') . '.zip';
                $zip = new \ZipArchive();
                if ($zip->open($tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true) {
                    $zip->addFromString('my_data_export.json', (string)$json);
                    $zip->close();
                    header('Content-Type: application/zip');
                    header('Content-Disposition: attachment; filename="infinity_learning_data_' . $uid . '.zip"');
                    header('Content-Length: ' . filesize($tmpZip));
                    readfile($tmpZip);
                    @unlink($tmpZip);
                    exit;
                }
            }

            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="infinity_learning_data_' . $uid . '.json"');
            echo $json;
            exit;
        }

        if (($_POST['dpdp_action'] ?? '') === 'erase_account') {
            $confirmPw = (string)($_POST['confirm_password'] ?? '');
            if ($confirmPw === '' || !Auth::verifyPassword($confirmPw, (string)$user['password_hash'])) {
                $error = 'Current password is incorrect. Erasure cancelled.';
            } else {
                $db->beginTransaction();
                try {
                    // Anonymize personal identifiers while preserving payment_transactions / fee records for statutory tax retention
                    $anonEmail = 'deleted_' . $uid . '_' . bin2hex(random_bytes(4)) . '@anonymized.local';
                    $anonPhone = 'DEL_' . $uid . '_' . bin2hex(random_bytes(3));
                    $db->prepare("UPDATE users SET email = ?, phone = ?, status = 'suspended' WHERE id = ?")->execute([$anonEmail, $anonPhone, $uid]);
                    try {
                        $db->prepare("UPDATE students SET full_name = 'Deleted User', school_name = NULL, city = NULL, state = NULL, district = NULL, pincode = NULL WHERE user_id = ?")->execute([$uid]);
                    } catch (\Throwable $e) {}
                    try {
                        $db->prepare("UPDATE teachers SET full_name = 'Deleted User' WHERE user_id = ?")->execute([$uid]);
                    } catch (\Throwable $e) {}
                    $db->prepare("INSERT INTO privacy_requests (user_id, request_type, full_name, email, details, ip_address, status, created_at) VALUES (?, 'deletion_erasure', 'Deleted User', ?, 'Self-service erasure completed; financial records retained per statutory requirement.', ?, 'completed', NOW())")
                       ->execute([$uid, $anonEmail, $_SERVER['REMOTE_ADDR'] ?? null]);
                    $db->commit();
                    Auth::bumpSessionVersion($uid);
                    Audit::log('dpdp.self_erasure', 'user', $uid);
                    Auth::logout();
                    Session::flash('success', 'Your personal data has been erased and your account deactivated.');
                    Helper::redirect('/login');
                } catch (\Throwable $e) {
                    $db->rollBack();
                    error_log('DPDP self erasure error: ' . $e->getMessage());
                    $error = 'Could not complete account erasure right now. Please try again.';
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['dpdp_action'])) {
    $requestType = $_POST['request_type'] ?? '';
    $fullName    = trim($_POST['full_name'] ?? '');
    $email       = strtolower(trim($_POST['email'] ?? ''));
    $phone       = trim($_POST['phone'] ?? '');
    $rel         = trim($_POST['relationship'] ?? 'Self');
    $details     = trim($_POST['details'] ?? '');

    // Nominee details for Section 14 DPDP
    $nomineeName = trim($_POST['nominee_name'] ?? '');
    $nomineeRel  = trim($_POST['nominee_rel'] ?? '');
    $nomineeContact = trim($_POST['nominee_contact'] ?? '');

    $validTypes = ['access_export', 'deletion_erasure', 'correction', 'marketing_optout', 'nomination'];

    if (!in_array($requestType, $validTypes, true)) {
        $error = 'Please select a valid request category under the DPDP Act 2023.';
    } elseif (empty($fullName) || empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please provide a valid full name and registered email address.';
    } elseif ($requestType === 'nomination' && (empty($nomineeName) || empty($nomineeContact))) {
        $error = 'Please provide the designated nominee\'s full name and contact information under Section 14.';
    } else {
        if ($requestType === 'nomination') {
            $nominationSummary = "NOMINEE DESIGNATION (Section 14 DPDP Act 2023):\n"
                               . "Nominee Name: {$nomineeName}\n"
                               . "Relationship: {$nomineeRel}\n"
                               . "Nominee Contact: {$nomineeContact}\n"
                               . (!empty($details) ? "Additional Instructions: {$details}\n" : "");
            $details = $nominationSummary;
        }

        try {
            $db = Database::connect();
            $stmt = $db->prepare("
                INSERT INTO privacy_requests 
                    (user_id, request_type, full_name, email, phone, relationship_to_student, details, ip_address, status, created_at)
                VALUES 
                    (?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW())
            ");
            $stmt->execute([
                $user ? (int)$user['id'] : null,
                $requestType,
                $fullName,
                $email,
                $phone ?: null,
                $rel ?: null,
                $details ?: null,
                $_SERVER['REMOTE_ADDR'] ?? null,
            ]);

            $reqId = $db->lastInsertId();
            Audit::log('privacy_request.submitted', 'user', $user ? (int)$user['id'] : null, [
                'request_id'   => $reqId,
                'request_type' => $requestType,
                'email'        => $email,
            ]);

            if ($requestType === 'nomination') {
                $msg = "Your statutory nomination request (#DSR-{$reqId}) under Section 14 of the Digital Personal Data Protection Act, 2023 has been recorded. Our Data Protection Cell will verify and log this representation within 30 days.";
            } else {
                $msg = "Your privacy request (#DSR-{$reqId}) has been successfully logged. In compliance with the Digital Personal Data Protection Act 2023 and global privacy frameworks, our Data Protection team will verify identity and fulfill your request within 30 days.";
            }
        } catch (\Throwable $e) {
            $error = 'An error occurred while logging your request. Please email info@infintylearning.net directly.';
        }
    }
}

require \App\Helper::view('layouts/header.php');
?>

<section class="page-hero">
    <div class="container">
        <div class="page-hero-inner">
            <div class="page-hero-text">
                <span class="kicker">🛡️ DPDP ACT 2023 · STATUTORY PORTAL</span>
                <h1>Data Principal Rights &amp; Nomination Portal</h1>
                <p>
                    Exercise your statutory rights under the <em>Digital Personal Data Protection Act, 2023</em> 
                    (Sections 6, 11, 12, 13 &amp; 14) and applicable data privacy regulations.
                </p>
            </div>
        </div>
    </div>
</section>

<section class="section">
    <div class="container-narrow">
        <div class="card" style="padding:32px; border-radius:14px; box-shadow:0 4px 20px rgba(0,0,0,0.04);">
            <?php if ($user): ?>
                <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:12px; padding:18px; margin-bottom:24px;">
                    <h3 style="margin:0 0 8px; font-size:16px; color:#0F172A;">Self-Service Data Export &amp; Account Erasure</h3>
                    <p style="font-size:13px; color:#475569; margin:0 0 12px;">Download your personal data (JSON/ZIP) or permanently anonymize your profile. Financial receipts are retained as required by Indian tax law.</p>
                    <div style="display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end;">
                        <form method="POST" action="/data-request" style="margin:0;">
                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                            <input type="hidden" name="dpdp_action" value="export_data">
                            <button type="submit" class="btn btn-secondary btn-sm">⬇ Download My Data (ZIP/JSON)</button>
                        </form>
                        <form method="POST" action="/data-request" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin:0;" onsubmit="return confirm('Permanently erase your personal profile and deactivate your account?');">
                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                            <input type="hidden" name="dpdp_action" value="erase_account">
                            <input type="password" name="confirm_password" required placeholder="Current password to erase" class="form-control" style="max-width:210px; font-size:13px;">
                            <button type="submit" class="btn btn-sm" style="background:#DC2626; color:#fff; border:none;">🗑 Erase My Account</button>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($msg): ?>
                <div style="background:#ECFDF5; border:1.5px solid #A7F3D0; border-radius:12px; padding:22px; color:#065F46; margin-bottom:24px;">
                    <h3 style="margin:0 0 8px; font-size:18px; font-weight:800; display:flex; align-items:center; gap:8px;">
                        <span>✓</span> Request Recorded Successfully
                    </h3>
                    <p style="margin:0; font-size:14px; line-height:1.65;"><?= htmlspecialchars($msg) ?></p>
                </div>
                <div style="text-align:center; display:flex; justify-content:center; gap:12px; flex-wrap:wrap;">
                    <a href="/privacy" class="btn btn-outline">Read Privacy Policy (DPDP 2023)</a>
                    <a href="/" class="btn btn-primary">Return to Homepage</a>
                </div>
            <?php else: ?>
                <?php if ($error): ?>
                    <div style="background:#FEF2F2; border:1.5px solid #FCA5A5; border-radius:10px; padding:16px; margin-bottom:24px; color:#991B1B; font-size:14px; font-weight:600; display:flex; align-items:center; gap:10px;">
                        <span>⚠️</span> <span><?= htmlspecialchars($error) ?></span>
                    </div>
                <?php endif; ?>

                <p style="font-size:14px; color:#475569; line-height:1.65; margin:0 0 24px;">
                    Infinity Learning is fully committed to user rights under the Indian Digital Personal Data Protection Act, 2023. 
                    Whether you are an independent candidate, a minor student's parent/guardian, or an educator, use this self-service 
                    form to submit verifiable data requests or designate a legal nominee.
                </p>

                <form method="POST" action="/data-request" id="dpdpRequestForm">
                    <div class="form-group" style="margin-bottom:20px;">
                        <label style="display:block; font-size:13.5px; font-weight:700; color:#0F172A; margin-bottom:6px;">Select Statutory Category *</label>
                        <select name="request_type" id="requestTypeSelect" onchange="handleRequestTypeChange()" required class="form-control" style="width:100%; padding:12px 14px; border:1.5px solid #CBD5E1; border-radius:10px; font-size:14px; background:#fff;">
                            <option value="access_export">📥 Data Access &amp; Summary (Section 11 DPDP Act — Download all records)</option>
                            <option value="deletion_erasure">🗑️ Data Deletion &amp; Account Erasure (Section 12 DPDP Act — Right to be Forgotten)</option>
                            <option value="correction">✏️ Data Rectification &amp; Profile Correction (Section 12 DPDP Act)</option>
                            <option value="nomination">🤝 Nomination of Representative (Section 14 DPDP Act 2023)</option>
                            <option value="marketing_optout">🚫 Marketing &amp; Communications Consent Withdrawal (Section 6(4))</option>
                        </select>
                    </div>

                    <!-- Dynamic Section 14 Nomination Sub-card -->
                    <div id="nominationFields" style="display:none; background:#F5F3FF; border:1.5px solid #DDD6FE; border-radius:10px; padding:18px; margin-bottom:22px;">
                        <h4 style="margin:0 0 6px; font-size:14px; font-weight:800; color:#5B21B6; display:flex; align-items:center; gap:8px;">
                            <span>🤝</span> Section 14 DPDP Act 2023 — Nominee Designation Details
                        </h4>
                        <p style="margin:0 0 14px; font-size:12.5px; color:#6D28D9; line-height:1.55;">
                            Under Section 14 of the DPDP Act 2023, you have the right to nominate an individual who will exercise 
                            your data rights in the event of your death or incapacity.
                        </p>
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:12px;">
                            <div>
                                <label style="display:block; font-size:12.5px; font-weight:700; color:#4C1D95; margin-bottom:4px;">Nominee Full Name *</label>
                                <input type="text" name="nominee_name" id="nomineeNameInput" placeholder="Legal name of nominee" class="form-control" style="width:100%; padding:10px 12px; border:1.5px solid #C4B5FD; border-radius:8px; font-size:13.5px;">
                            </div>
                            <div>
                                <label style="display:block; font-size:12.5px; font-weight:700; color:#4C1D95; margin-bottom:4px;">Relationship to You *</label>
                                <input type="text" name="nominee_rel" id="nomineeRelInput" placeholder="e.g. Spouse, Parent, Sibling, Legal Heir" class="form-control" style="width:100%; padding:10px 12px; border:1.5px solid #C4B5FD; border-radius:8px; font-size:13.5px;">
                            </div>
                        </div>
                        <div>
                            <label style="display:block; font-size:12.5px; font-weight:700; color:#4C1D95; margin-bottom:4px;">Nominee Contact Email or Phone *</label>
                            <input type="text" name="nominee_contact" id="nomineeContactInput" placeholder="Nominee's active email or phone number" class="form-control" style="width:100%; padding:10px 12px; border:1.5px solid #C4B5FD; border-radius:8px; font-size:13.5px;">
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:18px;">
                        <div>
                            <label style="display:block; font-size:13.5px; font-weight:700; color:#0F172A; margin-bottom:6px;">Applicant Full Name *</label>
                            <input type="text" name="full_name" required value="<?= htmlspecialchars($user['full_name'] ?? '') ?>" placeholder="Your legal name" class="form-control" style="width:100%; padding:11px 14px; border:1.5px solid #CBD5E1; border-radius:8px; font-size:14px;">
                        </div>
                        <div>
                            <label style="display:block; font-size:13.5px; font-weight:700; color:#0F172A; margin-bottom:6px;">Registered Email Address *</label>
                            <input type="email" name="email" required value="<?= htmlspecialchars($user['email'] ?? '') ?>" placeholder="name@example.com" class="form-control" style="width:100%; padding:11px 14px; border:1.5px solid #CBD5E1; border-radius:8px; font-size:14px;">
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:18px;">
                        <div>
                            <label style="display:block; font-size:13.5px; font-weight:700; color:#0F172A; margin-bottom:6px;">Contact Phone Number</label>
                            <input type="tel" name="phone" value="<?= htmlspecialchars($user['phone'] ?? '') ?>" placeholder="+91 98765 43210" class="form-control" style="width:100%; padding:11px 14px; border:1.5px solid #CBD5E1; border-radius:8px; font-size:14px;">
                        </div>
                        <div>
                            <label style="display:block; font-size:13.5px; font-weight:700; color:#0F172A; margin-bottom:6px;">Applicant Capacity *</label>
                            <select name="relationship" class="form-control" style="width:100%; padding:11px 14px; border:1.5px solid #CBD5E1; border-radius:8px; font-size:14px; background:#fff;">
                                <option value="Self">I am the primary Data Principal (Student / Candidate / Teacher / Admin)</option>
                                <option value="Parent/Guardian">I am the Parent / Legal Guardian of a minor student (§ 9 DPDP)</option>
                                <option value="Nominee">I am the Designated Nominee of a Data Principal (§ 14 DPDP)</option>
                                <option value="School Administrator">I am an authorized School Administrator</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:22px;">
                        <label style="display:block; font-size:13.5px; font-weight:700; color:#0F172A; margin-bottom:6px;">Specific Context or Instructions</label>
                        <textarea name="details" rows="3" placeholder="Please specify if this applies to a specific course, BPSC score, school record, or certificate..." class="form-control" style="width:100%; padding:11px 14px; border:1.5px solid #CBD5E1; border-radius:8px; font-size:14px;"></textarea>
                    </div>

                    <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; padding:16px; margin-bottom:24px; font-size:12.5px; color:#475569; line-height:1.6;">
                        🛡️ <strong>Statutory Timeline &amp; Identity Verification:</strong> Pursuant to Section 13 of the DPDP Act 2023, your request will receive an acknowledgement within 48 hours and complete resolution within <strong>30 calendar days</strong>. For security, we may send a verification email or OTP before processing irreversible actions. If unresolved within 30 days, you have the statutory right to approach the <strong>Data Protection Board of India (DPBI)</strong>.
                    </div>

                    <button type="submit" class="btn btn-primary btn-block btn-lg" style="width:100%; padding:14px; font-size:15px; font-weight:700; border-radius:10px; cursor:pointer;">
                        Submit Official Request Under DPDP Act 2023 →
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</section>

<script>
function handleRequestTypeChange() {
    const select = document.getElementById('requestTypeSelect');
    const nomBox = document.getElementById('nominationFields');
    const nomName = document.getElementById('nomineeNameInput');
    const nomRel = document.getElementById('nomineeRelInput');
    const nomContact = document.getElementById('nomineeContactInput');

    if (select && select.value === 'nomination') {
        if (nomBox) nomBox.style.display = 'block';
        if (nomName) nomName.required = true;
        if (nomRel) nomRel.required = true;
        if (nomContact) nomContact.required = true;
    } else {
        if (nomBox) nomBox.style.display = 'none';
        if (nomName) nomName.required = false;
        if (nomRel) nomRel.required = false;
        if (nomContact) nomContact.required = false;
    }
}
document.addEventListener('DOMContentLoaded', handleRequestTypeChange);
</script>

<?php require \App\Helper::view('layouts/footer.php'); ?>
