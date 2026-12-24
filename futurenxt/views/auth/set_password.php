<?php
declare(strict_types=1);

use App\Session;
use App\Helper;
use App\FutureNxt\Database;
use App\FutureNxt\EmailNotifier;
use App\FutureNxt\Employee;

Session::start();
$db = Database::connect();
EmailNotifier::ensurePasswordTokensTable($db);

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$error = '';
$success = '';
$tokenRow = null;

if ($token !== '' && preg_match('/^[a-f0-9]{64}$/', $token)) {
    $stmt = $db->prepare("
        SELECT pt.*, e.full_name, e.email, e.emp_code
        FROM fnx_password_tokens pt
        JOIN fnx_employees e ON e.id = pt.employee_id
        WHERE pt.token_hash = ? AND pt.used_at IS NULL AND pt.expires_at > NOW()
        LIMIT 1
    ");
    $stmt->execute([hash('sha256', $token)]);
    $tokenRow = $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        $error = 'Security token expired. Please refresh and try again.';
    } elseif (!$tokenRow) {
        $error = 'This set-password link is invalid or has expired.';
    } else {
        $pass = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (strlen($pass) < 8) {
            $error = 'Password must be at least 8 characters long.';
        } elseif ($pass !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $newHash = password_hash($pass, PASSWORD_ARGON2ID);
            $newSalt = Employee::extractSalt($newHash);
            \App\FutureNxt\Auth::ensureSessionVersionColumn($db);
            $db->beginTransaction();
            try {
                $db->prepare("UPDATE fnx_employees SET password_hash = ?, password_salt = ?, session_version = COALESCE(session_version, 1) + 1 WHERE id = ?")
                   ->execute([$newHash, $newSalt, (int)$tokenRow['employee_id']]);
                $db->prepare("UPDATE fnx_password_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL")
                   ->execute([(int)$tokenRow['id']]);
                $db->commit();
                $success = 'Your password has been set! You can now sign in.';
                $tokenRow = null;
            } catch (\Throwable $e) {
                $db->rollBack();
                $error = 'Unable to update password right now. Please try again.';
            }
        }
    }
}

$loginHref = ($_SERVER['HTTP_HOST'] ?? '') === 'futurenxt.infintylearning.net' ? '/login' : '/futurenxt/login';
$pageTitle = 'Set Portal Password — FutureNxt';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Helper::e($pageTitle) ?></title>
    <link rel="icon" href="/assets/img/logo.png">
    <style>
        body { margin:0; font-family:'Plus Jakarta Sans',system-ui,sans-serif; background:#F7EFE6; color:#1E1B18; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:20px; }
        .card { background:#fff; border:1px solid #EADBC8; border-radius:16px; padding:32px; max-width:440px; width:100%; box-shadow:0 12px 30px rgba(0,0,0,0.06); }
        h1 { margin:0 0 8px; font-size:22px; }
        .muted { color:#6B5E53; font-size:13.5px; margin:0 0 20px; }
        label { display:block; font-size:13px; font-weight:700; margin-bottom:6px; }
        input[type="password"] { width:100%; box-sizing:border-box; padding:10px 12px; border:1px solid #D5C7B8; border-radius:8px; font-size:14px; margin-bottom:14px; }
        .btn { display:inline-block; width:100%; text-align:center; background:#FF7A18; color:#fff; border:none; border-radius:8px; padding:12px 16px; font-size:14px; font-weight:700; cursor:pointer; text-decoration:none; box-sizing:border-box; }
        .alert { padding:10px 12px; border-radius:8px; font-size:13px; margin-bottom:14px; }
        .alert-err { background:#FEE2E2; color:#991B1B; }
        .alert-ok { background:#DCFCE7; color:#166534; }
    </style>
</head>
<body>
    <div class="card">
        <h1>Set Your FutureNxt Password</h1>
        <?php if ($success !== ''): ?>
            <div class="alert alert-ok"><?= Helper::e($success) ?></div>
            <a href="<?= Helper::e($loginHref) ?>" class="btn">Continue to Sign In →</a>
        <?php elseif (!$tokenRow): ?>
            <div class="alert alert-err"><?= Helper::e($error !== '' ? $error : 'This set-password link is invalid or has expired. Ask your admin to resend your onboarding email.') ?></div>
            <a href="<?= Helper::e($loginHref) ?>" class="btn">Back to Login</a>
        <?php else: ?>
            <p class="muted">Account: <strong><?= Helper::e($tokenRow['full_name']) ?></strong> (<?= Helper::e($tokenRow['emp_code']) ?>)</p>
            <?php if ($error !== ''): ?><div class="alert alert-err"><?= Helper::e($error) ?></div><?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                <input type="hidden" name="token" value="<?= Helper::e($token) ?>">
                <label for="pw">New Password (min 8 characters)</label>
                <input id="pw" type="password" name="password" minlength="8" required>
                <label for="pw2">Confirm Password</label>
                <input id="pw2" type="password" name="confirm_password" minlength="8" required>
                <button type="submit" class="btn">Save Password &amp; Continue →</button>
            </form>
        <?php endif; ?>
    </div>
</body>
</html>
