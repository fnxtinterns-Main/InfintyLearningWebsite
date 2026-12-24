<?php
declare(strict_types=1);

namespace App\FutureNxt;

use App\Helper;

final class Auth
{
    private static bool $svChecked = false;

    public static function ensureSessionVersionColumn(\PDO $db): void
    {
        if (self::$svChecked) return;
        self::$svChecked = true;
        try {
            $col = $db->query("SHOW COLUMNS FROM fnx_employees LIKE 'session_version'")->fetch();
            if (!$col) {
                $db->exec("ALTER TABLE fnx_employees ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1");
            }
        } catch (\Throwable $e) {
            // Ignore if table doesn't exist yet (e.g. unit test)
        }
    }

    public static function bootstrapAdminFromEnv(\PDO $db): void
    {
        if (!class_exists('\\App\\Env')) return;
        \App\Env::load();
        $email = strtolower(trim((string)\App\Env::get('FNX_BOOTSTRAP_ADMIN_EMAIL', '')));
        $pass  = (string)\App\Env::get('FNX_BOOTSTRAP_ADMIN_PASSWORD', '');
        if ($email === '' || $pass === '') return;

        $count = (int)$db->query("SELECT COUNT(*) FROM fnx_employees WHERE role = 'admin'")->fetchColumn();
        if ($count > 0) return;

        $name = trim((string)\App\Env::get('FNX_BOOTSTRAP_ADMIN_NAME', 'FutureNxt Administrator')) ?: 'FutureNxt Administrator';
        $hash = password_hash($pass, PASSWORD_ARGON2ID);
        $salt = Employee::extractSalt($hash);
        $stmt = $db->prepare("
            INSERT INTO fnx_employees (emp_code, email, password_hash, password_salt, full_name, role, designation, department, status, session_version, created_at)
            VALUES ('FNX-ADMIN', ?, ?, ?, ?, 'admin', 'System Administrator', 'Operations', 'active', 1, NOW())
        ");
        $stmt->execute([$email, $hash, $salt, $name]);
    }

    public static function check(): bool
    {
        if (class_exists('\\App\\Session')) {
            \App\Session::start();
        } elseif (session_status() === PHP_SESSION_NONE) {
            @ini_set('session.gc_maxlifetime', '2592000');
            @ini_set('session.cookie_lifetime', '2592000');
            session_start();
        }

        if (!empty($_SESSION['fnx_logged_in']) && !empty($_SESSION['fnx_user_id'])) {
            return true;
        }

        // Auto-restore login from persistent cookie so user is never logged out unless they click logout
        if (!empty($_COOKIE['fnx_persistent'])) {
            try {
                $raw = base64_decode((string)$_COOKIE['fnx_persistent'], true);
                if ($raw) {
                    $token = json_decode($raw, true);
                    if (!empty($token['id']) && ($token['exp'] ?? 0) > time()) {
                        $db = Database::connect();
                        $stmt = $db->prepare("SELECT * FROM fnx_employees WHERE id = ? LIMIT 1");
                        $stmt->execute([(int)$token['id']]);
                        $emp = $stmt->fetch();
                        if ($emp && !in_array($emp['status'], ['suspended', 'terminated'], true)
                            && !($emp['status'] === 'resigned' && !empty($emp['notice_end_date']) && strtotime($emp['notice_end_date']) < strtotime(date('Y-m-d')))) {
                            $cookieKey = \App\Env::get('FNX_COOKIE_SECRET', \App\Env::get('APP_KEY', ''));
                            $sigPayload = (string)$emp['id'] . '|' . strtolower((string)$emp['email']) . '|' . (int)($token['exp'] ?? 0) . '|' . (string)$emp['password_hash'];
                            $expectedSig = hash_hmac('sha256', $sigPayload, $cookieKey);
                            if ($cookieKey !== '' && !empty($token['sig']) && hash_equals($expectedSig, (string)$token['sig'])) {
                                $_SESSION['fnx_logged_in'] = true;
                                $_SESSION['fnx_user_id']   = (int)$emp['id'];
                                $_SESSION['fnx_emp_code']  = $emp['emp_code'];
                                $_SESSION['fnx_email']     = $emp['email'];
                                $_SESSION['fnx_full_name'] = $emp['full_name'];
                                $_SESSION['fnx_role']      = $emp['role'];
                                $_SESSION['fnx_designation']= $emp['designation'];
                                $_SESSION['fnx_photo']     = $emp['photo_path'] ?? null;
                                $_SESSION['fnx_session_version'] = (int)($emp['session_version'] ?? 1);
                                return true;
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {}
        }

        return false;
    }

    public static function user(): ?array
    {
        if (!self::check()) return null;
        $id = (int)$_SESSION['fnx_user_id'];
        try {
            $db = Database::connect();
            $stmt = $db->prepare("SELECT * FROM fnx_employees WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $user = $stmt->fetch();
            if ($user) return $user;
        } catch (\Throwable $e) {
            error_log('FutureNxt Auth::user DB error: ' . $e->getMessage());
        }

        return null;
    }

    public static function id(): ?int
    {
        return isset($_SESSION['fnx_user_id']) ? (int)$_SESSION['fnx_user_id'] : null;
    }

    public static function role(): ?string
    {
        return $_SESSION['fnx_role'] ?? null;
    }

    public static function code(): ?string
    {
        return $_SESSION['fnx_emp_code'] ?? null;
    }

    public static function name(): string
    {
        return (string)($_SESSION['fnx_full_name'] ?? 'User');
    }

    public static function isAdminOrExec(): bool
    {
        $role = self::role();
        return in_array($role, ['admin', 'ceo', 'cto'], true);
    }

    public static function isManagerOrAbove(): bool
    {
        $role = self::role();
        if (in_array($role, ['admin', 'ceo', 'cto', 'office_manager', 'manager'], true)) {
            return true;
        }
        $desig = strtolower($_SESSION['fnx_designation'] ?? '');
        return str_contains($desig, 'in-charge') || str_contains($desig, 'incharge');
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            if ((!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax']) || isset($_GET['ajax'])) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(401);
                echo json_encode(['success' => false, 'error' => 'Your session has expired. Please refresh the page and sign in again.', 'session_expired' => true]);
                exit;
            }
            $_SESSION['fnx_redirect_after_login'] = $_SERVER['REQUEST_URI'] ?? '/futurenxt/dashboard';
            header('Location: /futurenxt/login');
            exit;
        }

        $user = self::user();
        if (!$user || in_array(strtolower((string)($user['status'] ?? '')), ['suspended', 'terminated'], true)) {
            self::logout();
            if ((!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax']) || isset($_GET['ajax'])) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Account access suspended or terminated.', 'suspended' => true]);
                exit;
            }
            header('Location: /futurenxt/login?error=suspended');
            exit;
        }
        $_SESSION['fnx_role']        = (string)($user['role'] ?? 'employee');
        $_SESSION['fnx_designation'] = (string)($user['designation'] ?? '');
        $dbVer   = (int)($user['session_version'] ?? 1);
        $sessVer = (int)($_SESSION['fnx_session_version'] ?? 0);
        if ($sessVer !== $dbVer) {
            self::logout();
            if ((!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax']) || isset($_GET['ajax'])) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(401);
                echo json_encode(['success' => false, 'error' => 'Session invalidated after password change. Please log in again.', 'session_expired' => true]);
                exit;
            }
            header('Location: /futurenxt/login?error=session_invalidated');
            exit;
        }
    }

    public static function requireAdminOrExec(): void
    {
        self::requireLogin();
        if (!self::isAdminOrExec()) {
            if ((!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax']) || isset($_GET['ajax'])) {
                header('Content-Type: application/json; charset=utf-8');
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Access Denied: You do not have administrative permissions to perform this action.']);
                exit;
            }
            http_response_code(403);
            exit('Access Denied: You do not have administrative permissions to view this section.');
        }
    }

    public static function login(string $identity, string $password, bool $rememberMe = true): array
    {
        $identity = trim($identity);
        if ($identity === '' || $password === '') {
            return ['success' => false, 'error' => 'Please provide your Email/ID and Password.'];
        }

        // Allow alias for admin account (fnxt.admin@gmail.com or fnxt.interns@gmail.com or FNX-ADMIN)
        $lookupEmail = strtolower($identity);
        if ($lookupEmail === 'fnxt.admin@gmail.com') {
            $lookupEmail = 'fnxt.interns@gmail.com';
        }

        $db = Database::connect();
        self::ensureSessionVersionColumn($db);
        self::bootstrapAdminFromEnv($db);
        $stmt = $db->prepare("
            SELECT * FROM fnx_employees 
            WHERE (email = ? OR emp_code = ?) 
            LIMIT 1
        ");
        $stmt->execute([$lookupEmail, strtoupper($identity)]);
        $employee = $stmt->fetch();

        if (!$employee) {
            return ['success' => false, 'error' => 'Invalid credentials. No employee record found.'];
        }

        if ($employee['status'] === 'suspended') {
            return ['success' => false, 'error' => 'Your account has been suspended by administration. Access to the portal is temporarily disabled. Please contact HR.'];
        }

        if ($employee['status'] === 'terminated') {
            return ['success' => false, 'error' => 'Your employment has been terminated. Portal access has been permanently revoked.'];
        }

        if ($employee['status'] === 'resigned' && !empty($employee['notice_end_date']) && strtotime($employee['notice_end_date']) < strtotime(date('Y-m-d'))) {
            return ['success' => false, 'error' => 'Your 15-day notice period has concluded. Thank you for your service with FutureNxt.'];
        }

        $pwMatches = password_verify($password, $employee['password_hash']);

        if (!$pwMatches) {
            return ['success' => false, 'error' => 'Invalid password. Please check your credentials.'];
        }

        // Automatic upgrade to Argon2id and persist salt if rehash is needed
        if (password_needs_rehash($employee['password_hash'], PASSWORD_ARGON2ID) || empty($employee['password_salt'])) {
            $newHash = password_hash($password, PASSWORD_ARGON2ID);
            $newSalt = Employee::extractSalt($newHash);
            $uStmt = $db->prepare("UPDATE fnx_employees SET password_hash = ?, password_salt = ? WHERE id = ?");
            $uStmt->execute([$newHash, $newSalt, $employee['id']]);
            $employee['password_hash'] = $newHash;
            $employee['password_salt'] = $newSalt;
        }

        if (class_exists('\\App\\Session')) {
            \App\Session::start();
        } elseif (session_status() === PHP_SESSION_NONE) {
            @ini_set('session.gc_maxlifetime', '2592000');
            @ini_set('session.cookie_lifetime', '2592000');
            session_start();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        $_SESSION['fnx_logged_in'] = true;
        $_SESSION['fnx_user_id']   = (int)$employee['id'];
        $_SESSION['fnx_emp_code']  = $employee['emp_code'];
        $_SESSION['fnx_email']     = $employee['email'];
        $_SESSION['fnx_full_name'] = $employee['full_name'];
        $_SESSION['fnx_role']      = $employee['role'];
        $_SESSION['fnx_designation']= $employee['designation'];
        $_SESSION['fnx_photo']     = $employee['photo_path'] ?? null;
        $_SESSION['fnx_session_version'] = (int)($employee['session_version'] ?? 1);

        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                    || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
                    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

        // Set persistent HMAC token for 1 year when Remember Me is enabled
        if ($rememberMe) {
            $cookieKey = \App\Env::get('FNX_COOKIE_SECRET', \App\Env::get('APP_KEY', ''));
            $exp = time() + (365 * 86400);
            $sig = hash_hmac('sha256', (string)$employee['id'] . '|' . strtolower((string)$employee['email']) . '|' . $exp . '|' . (string)$employee['password_hash'], $cookieKey);
            $tokenData = [
                'id'   => (int)$employee['id'],
                'sig'  => $sig,
                'exp'  => $exp
            ];
            $cookieVal = base64_encode(json_encode($tokenData));
            setcookie('fnx_persistent', $cookieVal, [
                'expires'  => time() + (365 * 86400),
                'path'     => '/',
                'httponly' => true,
                'secure'   => $isSecure,
                'samesite' => 'Lax'
            ]);
        } else {
            setcookie('fnx_persistent', '', [
                'expires'  => time() - 86400,
                'path'     => '/',
                'httponly' => true,
                'secure'   => $isSecure,
                'samesite' => 'Lax'
            ]);
            unset($_COOKIE['fnx_persistent']);
        }

        // Update last login
        try {
            $up = $db->prepare("UPDATE fnx_employees SET last_login_at = NOW() WHERE id = ?");
            $up->execute([(int)$employee['id']]);
        } catch (\Throwable $e) {}

        Audit::log('login', 'employee', (int)$employee['id'], 'User logged into FutureNxt portal', (int)$employee['id']);

        return ['success' => true, 'employee' => $employee];
    }

    public static function logout(): void
    {
        if (class_exists('\\App\\Session')) {
            \App\Session::start();
        } elseif (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        unset(
            $_SESSION['fnx_logged_in'],
            $_SESSION['fnx_user_id'],
            $_SESSION['fnx_emp_code'],
            $_SESSION['fnx_email'],
            $_SESSION['fnx_full_name'],
            $_SESSION['fnx_role'],
            $_SESSION['fnx_designation'],
            $_SESSION['fnx_photo'],
            $_SESSION['fnx_session_version']
        );

        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                    || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
                    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

        // Clear persistent cookie
        setcookie('fnx_persistent', '', [
            'expires'  => time() - 86400,
            'path'     => '/',
            'httponly' => true,
            'secure'   => $isSecure,
            'samesite' => 'Lax'
        ]);
        unset($_COOKIE['fnx_persistent']);
    }
}
