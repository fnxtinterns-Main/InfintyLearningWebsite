<?php
/**
 * Infinity Learning - Authentication Controller
 * Manages user authentication, credential verification, and role session management
 */

if (!defined('BPSC_PORTAL')) {
    define('BPSC_PORTAL', true);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/UserManager.php';

class Auth {
    /**
     * Authenticate user using Email/Identifier & Password
     */
    public static function attempt(string $identifier, string $password, string $expectedRole = ROLE_STUDENT, bool $rememberMe = true): array {
        $identifier = trim($identifier);

        if (empty($identifier) || empty($password)) {
            return ['success' => false, 'message' => 'Please provide both your registered identifier and security key.'];
        }

        // Authenticate against registered users in SQL database
        $user = UserManager::findByIdentifier($identifier);
        if ($user) {
            $isPasswordValid = false;

            if (!empty($user['password_hash']) && password_verify($password, $user['password_hash'])) {
                $isPasswordValid = true;
            }

            if ($isPasswordValid) {
                $actualRole   = strtolower(trim((string)($user['role'] ?? ROLE_STUDENT)));
                $expectedRole = strtolower(trim((string)($expectedRole ?: ROLE_STUDENT)));

                // STRICT ROLE ENFORCEMENT:
                // Only teacher can login to teacher, student to student, and admin to admin.
                if ($actualRole !== $expectedRole) {
                    $roleDisplayNames = [
                        ROLE_STUDENT => 'Student / Candidate',
                        ROLE_TEACHER => 'Faculty / Teacher',
                        ROLE_ADMIN   => 'Platform Administrator'
                    ];
                    $actualLabel   = $roleDisplayNames[$actualRole] ?? ucfirst($actualRole);
                    $expectedLabel = $roleDisplayNames[$expectedRole] ?? ucfirst($expectedRole);

                    return [
                        'success' => false,
                        'message' => "Access Denied: Your account is registered as {$actualLabel}. You cannot log into the {$expectedLabel} portal."
                    ];
                }

                $targetRole = $actualRole;

                // Strict Gate for Teachers: Check Approval Status
                if (($user['role'] ?? '') === ROLE_TEACHER || $targetRole === ROLE_TEACHER) {
                    $status = strtolower($user['status'] ?? 'pending');
                    if ($status === 'pending') {
                        return [
                            'success' => false,
                            'approval_pending' => true,
                            'message' => 'Your teacher registration is currently PENDING Admin approval. Please wait for the administrator to verify and approve your account before logging in.'
                        ];
                    }
                    if ($status === 'declined') {
                        return [
                            'success' => false,
                            'approval_declined' => true,
                            'message' => 'Your faculty onboarding application has been DECLINED by the administrator. Access to the Faculty Terminal is not permitted.'
                        ];
                    }
                    if ($status === 'removed' || $status === 'suspended') {
                        return [
                            'success' => false,
                            'message' => 'Your faculty account access has been revoked or removed by the platform administrator.'
                        ];
                    }
                }

                // If candidate is suspended
                if (($user['role'] ?? '') === ROLE_STUDENT && ($user['status'] ?? '') === 'suspended') {
                    return ['success' => false, 'message' => 'Your candidate account has been suspended. Please contact portal support.'];
                }

                $user = UserManager::formatUserData($user);

                // Upgrade to Argon2id and persist salt if rehash is needed
                if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID) || empty($user['password_salt'])) {
                    $newHash = password_hash($password, PASSWORD_ARGON2ID);
                    $pwParts = explode('$', $newHash);
                    $newSalt = $pwParts[4] ?? '';
                    try {
                        Database::execute(
                            "UPDATE users SET password_hash = :hash, password_salt = :salt WHERE id = :id",
                            [':hash' => $newHash, ':salt' => $newSalt, ':id' => $user['id']]
                        );
                        $user['password_hash'] = $newHash;
                        $user['password_salt'] = $newSalt;
                    } catch (\Throwable $e) {}
                }

                $authData = self::buildAuthData($user, $targetRole);
                self::setSession($authData);
                if ($rememberMe) {
                    self::setRememberCookie($user);
                } else {
                    self::clearRememberCookie();
                }
                return [
                    'success' => true,
                    'user' => $authData,
                    'message' => 'Welcome ' . htmlspecialchars($user['name']) . '! Logged in as ' . $authData['badge']
                ];
            } else {
                return ['success' => false, 'message' => 'Incorrect password entered. Please try again.'];
            }
        }

        return ['success' => false, 'message' => 'No active registered account found matching these credentials. Please check your details or register a new account.'];
    }

    public static function getBadgeForRole(string $role): string {
        return match ($role) {
            ROLE_ADMIN => 'AIVERSE Admin Central',
            ROLE_TEACHER => 'Faculty Terminal',
            default => 'Candidate Terminal'
        };
    }

    public static function setSession(array $user): void {
        $_SESSION['bpsc_user'] = $user;
        $_SESSION['bpsc_logged_in'] = true;
    }

    private static function buildAuthData(array $user, string $targetRole): array {
        return [
            'id' => $user['id'],
            'user_id' => $user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'phone' => $user['phone'] ?? '',
            'role' => $targetRole,
            'level_label' => $user['level_label'] ?? 'Classes 6–8',
            'district' => $user['district'] ?? 'Patna',
            'badge' => self::getBadgeForRole($targetRole),
            'subLabel' => $user['name'] . ' · ' . ($user['level_label'] ?? ucfirst($targetRole) . ' Terminal'),
            'subscription' => $user['subscription'],
            'achievements' => $user['achievements'],
            'auth_source' => 'registered_account'
        ];
    }

    private static function rememberSecret(): string {
        $envKey = (string)(getenv('APP_KEY') ?: ($_ENV['APP_KEY'] ?? ''));
        return ($envKey !== '' && $envKey !== 'default-random-secret-key-32ch') ? $envKey : '';
    }

    private static function isHttps(): bool {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
    }

    private static function setRememberCookie(array $user): void {
        $secret = self::rememberSecret();
        if ($secret === '') return;
        $exp = time() + (365 * 86400);
        $payload = (int)$user['id'] . '|' . strtolower((string)$user['email']) . '|' . $exp . '|' . (string)($user['password_hash'] ?? '');
        $sig = hash_hmac('sha256', $payload, $secret);
        $val = base64_encode(json_encode(['id' => (int)$user['id'], 'email' => (string)$user['email'], 'exp' => $exp, 'sig' => $sig]));
        setcookie('bpsc_remember', $val, [
            'expires'  => $exp,
            'path'     => '/',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function clearRememberCookie(): void {
        setcookie('bpsc_remember', '', [
            'expires'  => time() - 86400,
            'path'     => '/',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE['bpsc_remember']);
    }

    public static function check(): bool {
        if (!empty($_SESSION['bpsc_logged_in']) && !empty($_SESSION['bpsc_user'])) {
            return true;
        }
        if (empty($_COOKIE['bpsc_remember'])) {
            return false;
        }
        $raw = base64_decode((string)$_COOKIE['bpsc_remember'], true);
        $tok = $raw ? json_decode($raw, true) : null;
        if (!is_array($tok) || empty($tok['id']) || empty($tok['email']) || empty($tok['sig']) || (int)($tok['exp'] ?? 0) <= time()) {
            return false;
        }
        try {
            $user = UserManager::findByIdentifier((string)$tok['email']);
            if (!$user || (int)$user['id'] !== (int)$tok['id']) {
                return false;
            }
            $status = strtolower((string)($user['status'] ?? 'active'));
            if (in_array($status, ['suspended', 'declined', 'removed'], true)) {
                return false;
            }
            $secret = self::rememberSecret();
            if ($secret === '') {
                return false;
            }
            $payload = (int)$user['id'] . '|' . strtolower((string)$user['email']) . '|' . (int)$tok['exp'] . '|' . (string)($user['password_hash'] ?? '');
            $expected = hash_hmac('sha256', $payload, $secret);
            if (!hash_equals($expected, (string)$tok['sig'])) {
                return false;
            }
            $user = UserManager::formatUserData($user);
            $targetRole = strtolower(trim((string)($user['role'] ?? ROLE_STUDENT)));
            self::setSession(self::buildAuthData($user, $targetRole));
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function user(): ?array {
        return self::check() ? ($_SESSION['bpsc_user'] ?? null) : null;
    }

    public static function logout(): void {
        unset($_SESSION['bpsc_user']);
        unset($_SESSION['bpsc_logged_in']);
        self::clearRememberCookie();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function csrfToken(): string {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (empty($_SESSION['bpsc_csrf'])) {
            $_SESSION['bpsc_csrf'] = bin2hex(random_bytes(32));
        }
        return (string)$_SESSION['bpsc_csrf'];
    }

    public static function verifyCsrf(?string $token = null): bool {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $expected = (string)($_SESSION['bpsc_csrf'] ?? '');
        if ($expected === '') return false;
        $candidate = $token ?? ($_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        return is_string($candidate) && $candidate !== '' && hash_equals($expected, $candidate);
    }

    /** File-backed per-IP/key rate limiter (shared across requests without DB dependency). */
    public static function rateLimitHit(string $bucket, int $maxAttempts = 10, int $windowSeconds = 900): bool {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $file = sys_get_temp_dir() . '/bpsc_rl_' . hash('sha256', $bucket . '|' . $ip) . '.json';
        $now = time();
        $hits = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
        $hits = array_values(array_filter($hits, static fn($ts) => is_int($ts) && $ts > ($now - $windowSeconds)));
        if (count($hits) >= $maxAttempts) {
            return false;
        }
        $hits[] = $now;
        @file_put_contents($file, json_encode($hits), LOCK_EX);
        return true;
    }
}
