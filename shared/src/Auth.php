<?php
declare(strict_types=1);

namespace App;

final class Auth
{
    private static ?array $cachedUser = null;
    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public static function extractSalt(string $hash): string
    {
        if (strpos($hash, '$argon2') === 0) {
            $parts = explode('$', $hash);
            return $parts[4] ?? '';
        }
        if (strpos($hash, '$2y$') === 0 || strpos($hash, '$2a$') === 0) {
            return substr($hash, 7, 22);
        }
        return '';
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function createUser(array $data): int
    {
        $db = Database::connect();
        $uuid = self::uuid();
        $pwHash = self::hashPassword($data['password']);
        $pwSalt = self::extractSalt($pwHash);

        $stmt = $db->prepare("
            INSERT INTO users
                (uuid, email, phone, password_hash, password_salt, role, school_id, status, phone_verified_at, terms_accepted_at, terms_accepted_ip, parent_consent_at, marketing_consent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?)
        ");
        $stmt->execute([
            $uuid,
            strtolower(trim($data['email'])),
            trim($data['phone']),
            $pwHash,
            $pwSalt,
            $data['role'],
            !empty($data['school_id']) ? (int)$data['school_id'] : null,
            $data['status'] ?? STATUS_PENDING,
            $data['terms_accepted_at'] ?? date('Y-m-d H:i:s'),
            $data['terms_accepted_ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? null),
            $data['parent_consent_at'] ?? null,
            !empty($data['marketing_consent']) ? 1 : 0,
        ]);

        return (int) $db->lastInsertId();
    }

    public static function findByEmail(string $email): ?array
    {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([strtolower(trim($email))]);
        return $stmt->fetch() ?: null;
    }

    public static function findById(int $id): ?array
    {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public static function findStudentByUserId(int $userId): ?array
    {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT * FROM students WHERE user_id = ? LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    public static function findTeacherByUserId(int $userId): ?array
    {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT * FROM teachers WHERE user_id = ? LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    public static function login(string $email, string $password, bool $rememberMe = true): array
    {
        $user = self::findByEmail($email);
        if (!$user) {
            return ['success' => false, 'error' => 'Invalid credentials.'];
        }

        if ($user['status'] === STATUS_SUSPENDED) {
            return ['success' => false, 'error' => 'Account suspended. Contact support.'];
        }
        if ($user['status'] === STATUS_REJECTED) {
            return ['success' => false, 'error' => 'Your account was not approved by the school. Contact the school admin.'];
        }
        if (!self::verifyPassword($password, $user['password_hash'])) {
            return ['success' => false, 'error' => 'Invalid credentials.'];
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID) || empty($user['password_salt'])) {
            $newHash = self::hashPassword($password);
            $newSalt = self::extractSalt($newHash);
            $db = Database::connect();
            $db->prepare("UPDATE users SET password_hash = ?, password_salt = ? WHERE id = ?")
               ->execute([$newHash, $newSalt, $user['id']]);
            $user['password_hash'] = $newHash;
            $user['password_salt'] = $newSalt;
        }

        $isPending = ($user['status'] === STATUS_PENDING);

        self::establishSession($user);
        if ($rememberMe) {
            self::setRememberCookie($user);
        } else {
            self::clearRememberCookie();
        }
        self::updateLastLogin((int)$user['id']);

        return [
            'success' => true,
            'user'    => $user,
            'pending' => $isPending,
        ];
    }

    public static function establishSession(array $user): void
    {
        self::$cachedUser = $user;
        Session::regenerate();
        $_SESSION['user_id']         = (int) $user['id'];
        $_SESSION['role']            = $user['role'];
        $_SESSION['email']           = $user['email'];
        $_SESSION['school_id']       = $user['school_id'] ?? null;
        $_SESSION['status']          = $user['status'] ?? 'active';
        $_SESSION['session_version'] = (int) ($user['session_version'] ?? 1);
        $_SESSION['logged_in']       = true;
        $_SESSION['login_at']        = time();
    }

    public static function logout(): void
    {
        self::$cachedUser = null;
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params['path'], $params['domain'], $params['secure'], $params['httponly']);
            if (!empty($params['domain'])) {
                setcookie(session_name(), '', time() - 42000,
                    $params['path'], '', $params['secure'], $params['httponly']);
            }
        }
        session_destroy();
        self::clearRememberCookie();
    }

    private static function rememberCookieSecret(): string
    {
        $key = (string)Env::get('APP_KEY', '');
        if ($key === '') {
            throw new \RuntimeException('APP_KEY is not configured in environment.');
        }
        return $key;
    }

    private static function rememberCookieDomain(): string
    {
        $host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
        return ($host === 'infintylearning.net' || str_ends_with($host, '.infintylearning.net'))
            ? '.infintylearning.net'
            : '';
    }

    private static function isHttpsRequest(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
    }

    public static function setRememberCookie(array $user): void
    {
        $exp = time() + (365 * 86400);
        $payload = (int)$user['id'] . '|' . strtolower((string)$user['email']) . '|' . $exp . '|' . (string)($user['password_hash'] ?? '');
        $sig = hash_hmac('sha256', $payload, self::rememberCookieSecret());
        $val = base64_encode(json_encode(['id' => (int)$user['id'], 'exp' => $exp, 'sig' => $sig]));
        setcookie('il_remember', $val, [
            'expires'  => $exp,
            'path'     => '/',
            'domain'   => self::rememberCookieDomain(),
            'secure'   => self::isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function clearRememberCookie(): void
    {
        $domain = self::rememberCookieDomain();
        $secure = self::isHttpsRequest();
        setcookie('il_remember', '', ['expires' => time() - 86400, 'path' => '/', 'domain' => $domain, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        if ($domain !== '') {
            setcookie('il_remember', '', ['expires' => time() - 86400, 'path' => '/', 'domain' => '', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        }
        unset($_COOKIE['il_remember']);
    }

    public static function check(): bool
    {
        if (!empty($_SESSION['logged_in']) && !empty($_SESSION['user_id'])) {
            return true;
        }
        if (empty($_COOKIE['il_remember'])) {
            return false;
        }
        $raw = base64_decode((string)$_COOKIE['il_remember'], true);
        if (!$raw) {
            return false;
        }
        $tok = json_decode($raw, true);
        if (!is_array($tok) || empty($tok['id']) || empty($tok['sig']) || (int)($tok['exp'] ?? 0) <= time()) {
            return false;
        }
        try {
            $user = self::findById((int)$tok['id']);
            if (!$user || in_array($user['status'] ?? '', [STATUS_SUSPENDED, STATUS_REJECTED], true)) {
                return false;
            }
            $payload = (int)$user['id'] . '|' . strtolower((string)$user['email']) . '|' . (int)$tok['exp'] . '|' . (string)($user['password_hash'] ?? '');
            $expected = hash_hmac('sha256', $payload, self::rememberCookieSecret());
            if (!hash_equals($expected, (string)$tok['sig'])) {
                return false;
            }
            self::establishSession($user);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function user(): ?array
    {
        if (!self::check()) return null;
        $uid = (int)$_SESSION['user_id'];
        if (self::$cachedUser !== null && ((int)(self::$cachedUser['id'] ?? 0) === $uid)) {
            return self::$cachedUser;
        }
        $user = self::findById($uid);
        if (!$user || in_array($user['status'] ?? '', [STATUS_SUSPENDED, STATUS_REJECTED], true)) {
            self::logout();
            return null;
        }
        if (array_key_exists('session_version', $user)
            && isset($_SESSION['session_version'])
            && (int)$_SESSION['session_version'] !== (int)($user['session_version'] ?? 1)) {
            self::logout();
            return null;
        }
        // Keep session role/school/status fresh from DB
        $_SESSION['role']      = $user['role'];
        $_SESSION['school_id'] = $user['school_id'] ?? null;
        $_SESSION['status']    = $user['status'] ?? 'active';
        self::$cachedUser = $user;
        return self::$cachedUser;
    }

    public static function bumpSessionVersion(int $userId): int
    {
        $db = Database::connect();
        try {
            $col = $db->query("SHOW COLUMNS FROM users LIKE 'session_version'")->fetch();
            if (!$col) {
                $db->exec("ALTER TABLE users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1");
            }
            $db->prepare("UPDATE users SET session_version = COALESCE(session_version, 1) + 1 WHERE id = ?")->execute([$userId]);
            $stmt = $db->prepare("SELECT session_version FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            return (int)($stmt->fetchColumn() ?: 1);
        } catch (\Throwable $e) {
            return 1;
        }
    }

    public static function id(): ?int
    {
        return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    }

    public static function role(): ?string
    {
        if (self::check()) {
            $u = self::user();
            return $u['role'] ?? null;
        }
        return $_SESSION['role'] ?? null;
    }

    /** Super admin: role=admin AND school_id IS NULL. */
    public static function isSuperAdmin(): bool
    {
        if (self::role() !== 'admin') return false;
        $u = self::user();
        return empty($u['school_id']);
    }

    /** School admin: role=admin AND school_id is set. */
    public static function isSchoolAdmin(): bool
    {
        if (self::role() !== 'admin') return false;
        $u = self::user();
        return !empty($u['school_id']);
    }

    public static function schoolId(): ?int
    {
        $u = self::user();
        return $u && !empty($u['school_id']) ? (int)$u['school_id'] : null;
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            Helper::redirect('/login');
        }
        $u = self::user();
        if (!$u || in_array($u['status'] ?? '', [STATUS_SUSPENDED, STATUS_REJECTED], true)) {
            self::logout();
            Helper::redirect('/login');
        }
    }

    public static function requireRole(string ...$roles): void
    {
        self::requireLogin();
        if (!in_array(self::role(), $roles, true)) {
            http_response_code(403);
            exit('Forbidden');
        }
    }

    public static function requireTeacher(): array
    {
        self::requireRole('teacher');
        $u = self::user();
        if (!$u) {
            Helper::redirect('/login');
        }
        return $u;
    }

    /** Block everyone except school admins. Redirects super admins to /admin. */
    public static function requireSchoolAdmin(): int
    {
        self::requireLogin();
        if (self::isSchoolAdmin()) {
            return (int) self::schoolId();
        }
        if (self::isSuperAdmin()) {
            Helper::redirect('/admin');
        }
        http_response_code(403);
        exit('Forbidden — school admin access only.');
    }

    /** Block everyone except super admins. Redirects school admins to /school. */
    public static function requireSuperAdmin(): void
    {
        self::requireLogin();
        if (self::isSuperAdmin()) return;
        if (self::isSchoolAdmin()) {
            Helper::redirect('/school');
        }
        http_response_code(403);
        exit('Forbidden — super admin access only.');
    }

    private static function updateLastLogin(int $userId): void
    {
        Database::connect()
            ->prepare("UPDATE users SET last_login_at = NOW() WHERE id = ?")
            ->execute([$userId]);
    }

    public static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}