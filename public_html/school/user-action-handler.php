<?php
declare(strict_types=1);

// Find the app folder regardless of depth
if (!defined('APP_ROOT')) {
    $appRoot = is_dir(__DIR__ . '/../../infinitylearning')
        ? __DIR__ . '/../../infinitylearning'   // subfolder (admin/, teacher/, school/)
        : (is_dir(__DIR__ . '/../infinitylearning')
            ? __DIR__ . '/../infinitylearning'     // public_html/ root or nested
            : dirname(__DIR__, 2) . '/infinitylearning');
    define('APP_ROOT', $appRoot);
}

if (!file_exists(APP_ROOT . '/config/constants.php') || !file_exists(APP_ROOT . '/src/autoload.php')) {
    http_response_code(503);
    $mFile = dirname(__DIR__) . '/maintenance.html';
    if (file_exists($mFile)) {
        readfile($mFile);
    } else {
        echo 'Maintenance Break. Please check back shortly.';
    }
    exit;
}

require_once APP_ROOT . '/config/constants.php';
require_once APP_ROOT . '/src/autoload.php';

use App\{Session, Auth, School, Notification, Mailer, Helper, Database};

Session::start();
$schoolId = Auth::requireSchoolAdmin();
$me = Auth::user();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Helper::redirect('/school');
}
if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Invalid request.');
    Helper::redirect('/school');
}

$userId = (int)($_POST['user_id'] ?? 0);
$action = $_POST['action'] ?? '';

$allowedActions = ['approve','verify','manual_create_student','reject','suspend','reactivate','assign_class_teacher','assign_mentor'];
if (!in_array($action, $allowedActions, true)) {
    Session::flash('error', 'Invalid action.');
    Helper::redirect('/school');
}

$db = Database::connect();
$school = School::find($schoolId);

try {
    switch ($action) {
        case 'verify':
            if (School::approveUser($userId, $schoolId, (int)$me['id'])) {
                Session::flash('success', 'Student account verified and activated!');
            } else {
                Session::flash('error', 'Could not verify student account.');
            }
            Helper::redirect('/school/students');
            break;

        case 'manual_create_student':
            $fullName   = trim((string)($_POST['full_name'] ?? ''));
            $email      = strtolower(trim((string)($_POST['email'] ?? '')));
            $phoneRaw   = preg_replace('/\D+/', '', (string)($_POST['phone'] ?? ''));
            $classLevel = trim((string)($_POST['class_level'] ?? ''));
            $plainPass  = trim((string)($_POST['password'] ?? ''));

            if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($phoneRaw) < 10) {
                Session::flash('error', 'Please enter a valid name, email, and 10+ digit phone number.');
                Helper::redirect('/school/students');
            }
            $phone = strlen($phoneRaw) === 10 ? '+91' . $phoneRaw : '+' . $phoneRaw;

            $dup = $db->prepare("SELECT id, status FROM users WHERE email = ? OR phone = ? LIMIT 1");
            $dup->execute([$email, $phone]);
            $existingU = $dup->fetch();
            if ($existingU) {
                $db->prepare("UPDATE users SET status='active', school_id=?, phone_verified_at=COALESCE(phone_verified_at, NOW()), email_verified_at=COALESCE(email_verified_at, NOW()) WHERE id=?")
                   ->execute([$schoolId, (int)$existingU['id']]);
                Session::flash('success', 'Existing account verified & activated (' . $email . ').');
                Helper::redirect('/school/students');
            }

            $generated = false;
            if ($plainPass === '') {
                $plainPass = bin2hex(random_bytes(4)) . 'Qw1!';
                $generated = true;
            }
            $hash = Auth::hashPassword($plainPass);
            $salt = '';
            $uuid = Auth::uuid();

            $db->beginTransaction();
            try {
                $uIns = $db->prepare("
                    INSERT INTO users (uuid, email, phone, password_hash, password_salt, role, school_id, status, phone_verified_at, email_verified_at, terms_accepted_at)
                    VALUES (?, ?, ?, ?, ?, 'student', ?, 'active', NOW(), NOW(), NOW())
                ");
                $uIns->execute([$uuid, $email, $phone, $hash, $salt, $schoolId]);
                $newUid = (int)$db->lastInsertId();

                $sIns = $db->prepare("INSERT INTO students (user_id, full_name, current_class) VALUES (?, ?, ?)");
                $sIns->execute([$newUid, $fullName, $classLevel ?: null]);
                $db->commit();
                \App\Audit::log('school.manual_verify_create', 'user', $newUid, ['school_id' => $schoolId]);
                Session::flash('success', 'Student manually verified & created (' . $email . ')' . ($generated ? ' — Temp Password: ' . $plainPass : '.'));
            } catch (\Throwable $ce) {
                if ($db->inTransaction()) $db->rollBack();
                Session::flash('error', 'Failed to create student: ' . $ce->getMessage());
            }
            Helper::redirect('/school/students');
            break;

        case 'approve':
            if (School::approveUser($userId, $schoolId, (int)$me['id'])) {

                // ---- Fetch the user + name for the email ----
                $stmt = $db->prepare("SELECT id, email, role FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([$userId]);
                $user = $stmt->fetch();

                if ($user) {
                    $displayName = 'there';
                    if ($user['role'] === 'student') {
                        $n = $db->prepare("SELECT full_name FROM students WHERE user_id = ? LIMIT 1");
                        $n->execute([$userId]);
                        $row = $n->fetch();
                        if (!empty($row['full_name'])) $displayName = $row['full_name'];
                    } elseif ($user['role'] === 'teacher') {
                        $n = $db->prepare("SELECT full_name FROM teachers WHERE user_id = ? LIMIT 1");
                        $n->execute([$userId]);
                        $row = $n->fetch();
                        if (!empty($row['full_name'])) $displayName = $row['full_name'];
                    }

                    // ---- Send welcome EMAIL ----
                    try {
                        Mailer::send(
                            $user['email'],
                            '🎉 Your Infinity Learning account is approved',
                            Mailer::approvalEmail(
                                $displayName,
                                $user['email'],
                                $user['role'],
                                $school['name'] ?? null
                            )
                        );
                    } catch (\Throwable $e) {
                        error_log('Approval email failed: ' . $e->getMessage());
                    }

                    // ---- In-app notification ----
                    Notification::push(
                        $userId,
                        'account.approved',
                        'Your account was approved 🎉',
                        'Welcome to Infinity Learning! You can now log in and access your dashboard.',
                        '/dashboard'
                    );
                }

                Session::flash('success', 'User approved. Welcome email sent.');
            } else {
                Session::flash('error', 'User not found in your school.');
            }
            break;

        case 'reject':
            // Fetch user info before or after rejection
            $stmt = $db->prepare("SELECT id, email, role FROM users WHERE id = ? AND school_id = ? LIMIT 1");
            $stmt->execute([$userId, $schoolId]);
            $user = $stmt->fetch();

            if (School::rejectUser($userId, $schoolId)) {
                if ($user) {
                    $displayName = 'there';
                    if ($user['role'] === 'student') {
                        $n = $db->prepare("SELECT full_name FROM students WHERE user_id = ? LIMIT 1");
                        $n->execute([$userId]);
                        $row = $n->fetch();
                        if (!empty($row['full_name'])) $displayName = $row['full_name'];
                    } elseif ($user['role'] === 'teacher') {
                        $n = $db->prepare("SELECT full_name FROM teachers WHERE user_id = ? LIMIT 1");
                        $n->execute([$userId]);
                        $row = $n->fetch();
                        if (!empty($row['full_name'])) $displayName = $row['full_name'];
                    }
                    try {
                        Mailer::send(
                            $user['email'],
                            'Update on your Infinity Learning account application',
                            Mailer::accountRejectedEmail($displayName, $user['role'])
                        );
                    } catch (\Throwable $e) {
                        error_log('Reject email failed: ' . $e->getMessage());
                    }
                }
                Session::flash('success', 'User rejected and email notification sent.');
            } else {
                Session::flash('error', 'User not found in your school.');
            }
            break;

        case 'suspend':
            $check = $db->prepare("SELECT id, email, role FROM users WHERE id=? AND school_id=? LIMIT 1");
            $check->execute([$userId, $schoolId]);
            $user = $check->fetch();
            if ($user) {
                $db->prepare("UPDATE users SET status='suspended' WHERE id=?")->execute([$userId]);
                $displayName = 'there';
                if ($user['role'] === 'student') {
                    $n = $db->prepare("SELECT full_name FROM students WHERE user_id = ? LIMIT 1");
                    $n->execute([$userId]);
                    $row = $n->fetch();
                    if (!empty($row['full_name'])) $displayName = $row['full_name'];
                } elseif ($user['role'] === 'teacher') {
                    $n = $db->prepare("SELECT full_name FROM teachers WHERE user_id = ? LIMIT 1");
                    $n->execute([$userId]);
                    $row = $n->fetch();
                    if (!empty($row['full_name'])) $displayName = $row['full_name'];
                }
                try {
                    Mailer::send(
                        $user['email'],
                        'Important Notice: Account Suspended — Infinity Learning',
                        Mailer::accountSuspendedEmail($displayName, $user['role'])
                    );
                } catch (\Throwable $e) {
                    error_log('Suspension email failed: ' . $e->getMessage());
                }
                Session::flash('success', 'User suspended and email notification sent.');
            } else {
                Session::flash('error', 'User not found in your school.');
            }
            break;

        case 'reactivate':
            $check = $db->prepare("SELECT id FROM users WHERE id=? AND school_id=? LIMIT 1");
            $check->execute([$userId, $schoolId]);
            if ($check->fetch()) {
                $db->prepare("UPDATE users SET status='active' WHERE id=?")->execute([$userId]);
                Session::flash('success', 'User reactivated.');
            } else {
                Session::flash('error', 'User not found in your school.');
            }
            break;

        case 'assign_class_teacher':
            $grade = trim($_POST['class_teacher_grade'] ?? '');
            $section = trim($_POST['class_teacher_section'] ?? '');
            if (School::assignClassTeacher($userId, $schoolId, $grade, $section)) {
                Session::flash('success', $grade !== '' ? "Assigned as Class Teacher for $grade $section." : "Class Teacher assignment removed.");
            } else {
                Session::flash('error', 'Failed to assign class teacher. Please check permissions.');
            }
            break;

        case 'assign_mentor':
            $mentorUserId = !empty($_POST['mentor_user_id']) ? (int)$_POST['mentor_user_id'] : null;
            $studentIds = [];
            if (!empty($_POST['student_ids']) && is_array($_POST['student_ids'])) {
                $studentIds = array_map('intval', $_POST['student_ids']);
            } elseif ($userId > 0) {
                $studentIds = [$userId];
            }
            $assignedCount = School::assignMentor($studentIds, $mentorUserId, $schoolId);
            Session::flash('success', "Mentor assigned to $assignedCount student(s).");
            break;
    }
} catch (\Throwable $e) {
    error_log('School user action failed: ' . $e->getMessage());
    Session::flash('error', 'Action failed: ' . $e->getMessage());
}

// Redirect back to the referring list (teachers or students)
$referer = $_SERVER['HTTP_REFERER'] ?? '/school';
if (strpos($referer, '/school') === false) {
    $referer = '/school';
}
Helper::redirect($referer);