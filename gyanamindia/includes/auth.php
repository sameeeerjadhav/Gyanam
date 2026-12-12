<?php
/**
 * Authentication & Session Helpers — Gyanam Portal
 */

function portalRequestIsHttps(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    $fwd = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    return $fwd === 'https';
}

/** Hash a password with bcrypt (PASSWORD_DEFAULT). */
function portalPasswordHash(string $plain): string
{
    return password_hash($plain, PASSWORD_DEFAULT);
}

function portalPasswordIsHashed(string $stored): bool
{
    $info = password_get_info($stored);
    return isset($info['algo']) && $info['algo'] !== null && (int)$info['algo'] !== 0;
}

/**
 * Verify password against stored hash (or legacy plaintext once).
 * Callers must rehash/upgrade when portalPasswordNeedsRehash() is true.
 */
function portalPasswordVerify(string $plain, string $stored): bool
{
    if ($stored === '') {
        return false;
    }
    if (portalPasswordIsHashed($stored)) {
        return password_verify($plain, $stored);
    }
    // Legacy plaintext accounts only — upgraded to bcrypt on next successful login.
    return hash_equals($stored, $plain);
}

function portalPasswordNeedsRehash(string $stored): bool
{
    if (!portalPasswordIsHashed($stored)) {
        return true;
    }
    return password_needs_rehash($stored, PASSWORD_DEFAULT);
}

function portalClientIp(): string
{
    $candidates = [
        (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''),
        (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''),
        (string)($_SERVER['REMOTE_ADDR'] ?? ''),
    ];
    foreach ($candidates as $raw) {
        $raw = trim($raw);
        if ($raw === '') {
            continue;
        }
        // X-Forwarded-For may be a list — take the first public-looking hop.
        $parts = array_map('trim', explode(',', $raw));
        $ip = $parts[0] ?? '';
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }
    return '0.0.0.0';
}

function portalLoginLockDir(): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gyanam_login_lock';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function portalLoginLockPath(string $ip, string $username = ''): string
{
    $key = hash('sha256', strtolower(trim($username)) . '|' . $ip);
    return portalLoginLockDir() . DIRECTORY_SEPARATOR . $key . '.json';
}

/**
 * @return array{attempts:int,locked_until:int}
 */
function portalLoginLockRead(string $path): array
{
    $defaults = ['attempts' => 0, 'locked_until' => 0];
    if (!is_file($path)) {
        return $defaults;
    }
    $raw = @file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return $defaults;
    }
    return [
        'attempts' => max(0, (int)($data['attempts'] ?? 0)),
        'locked_until' => max(0, (int)($data['locked_until'] ?? 0)),
    ];
}

function portalLoginLockWrite(string $path, array $data): void
{
    @file_put_contents(
        $path,
        json_encode([
            'attempts' => (int)($data['attempts'] ?? 0),
            'locked_until' => (int)($data['locked_until'] ?? 0),
            'updated_at' => time(),
        ]),
        LOCK_EX
    );
    @chmod($path, 0600);
}

function startSecureSession(): void {
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Strict');
        if (portalRequestIsHttps()) {
            ini_set('session.cookie_secure', '1');
        }
        session_start();
    }
}

function isLoggedIn(): bool {
    startSecureSession();
    return isset($_SESSION['user_id'], $_SESSION['user_role']);
}

function getUserId(): ?int {
    return $_SESSION['user_id'] ?? null;
}

function getUserRole(): ?string {
    return $_SESSION['user_role'] ?? null;
}

function getUserName(): ?string {
    return $_SESSION['user_name'] ?? null;
}

function getLoginUsername(): ?string {
    return $_SESSION['username'] ?? null;
}

/**
 * Guard: require user to be logged in with one of the allowed roles.
 * Redirects to login page with error if not authorized.
 */
function requireLogin(array $allowedRoles = []): void {
    startSecureSession();
    if (!isLoggedIn()) {
        $_SESSION['login_error'] = 'Please log in to continue.';
        header('Location: /index.php');
        exit;
    }
    if (!empty($allowedRoles) && !in_array($_SESSION['user_role'], $allowedRoles, true)) {
        $_SESSION['login_error'] = 'Access denied. Insufficient permissions.';
        session_destroy();
        header('Location: /index.php');
        exit;
    }
    // One-time: title-case admission names so every student display is consistent
    if (function_exists('ensureAdmissionNamesTitleCased') && function_exists('getDBConnection')) {
        try {
            ensureAdmissionNamesTitleCased(getDBConnection());
        } catch (Throwable $e) { /* ignore */ }
    }
}

/**
 * Generate a CSRF token and store in session.
 */
function generateCSRFToken(): string {
    startSecureSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Validate submitted CSRF token.
 */
function validateCSRFToken(string $token): bool {
    startSecureSession();
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

/** Hidden input for HTML forms. */
function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="'
        . htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8')
        . '">';
}

/** Inline script that exposes the session CSRF token to page JS (window.GYANAM_CSRF). */
function csrfScriptTag(): string
{
    return '<script>window.GYANAM_CSRF=' . json_encode(generateCSRFToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
}

/** Read CSRF token from POST body or X-CSRF-Token header. */
function csrfTokenFromRequest(): string
{
    $token = (string)($_POST['csrf_token'] ?? '');
    if ($token === '') {
        $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    }
    return $token;
}

/**
 * Require a valid CSRF token on state-changing requests.
 * mode=json → 403 JSON and exit; mode=bool → return false without exiting.
 */
function requireValidCsrf(string $mode = 'json'): bool
{
    if (validateCSRFToken(csrfTokenFromRequest())) {
        return true;
    }
    if ($mode === 'bool') {
        return false;
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
    }
    echo json_encode([
        'success' => false,
        'message' => 'Invalid or expired security token. Please refresh the page and try again.',
    ]);
    exit;
}

/**
 * Rate-limit login attempts (IP + username file lock, plus session backup).
 * Lockout: 5 failures → 15 minutes.
 */
function isLoginLocked(?string $username = null): bool {
    startSecureSession();
    $now = time();

    if (isset($_SESSION['login_lockout']) && $now < (int)$_SESSION['login_lockout']) {
        return true;
    }
    if (isset($_SESSION['login_lockout']) && $now >= (int)$_SESSION['login_lockout']) {
        unset($_SESSION['login_attempts'], $_SESSION['login_lockout']);
    }

    $ip = portalClientIp();
    $userKey = $username !== null ? $username : (string)($_SESSION['login_lock_user'] ?? '');
    $path = portalLoginLockPath($ip, $userKey);
    $data = portalLoginLockRead($path);
    if ($data['locked_until'] > $now) {
        $_SESSION['login_lockout'] = $data['locked_until'];
        return true;
    }
    if ($data['locked_until'] > 0 && $data['locked_until'] <= $now) {
        @unlink($path);
    }
    return false;
}

function recordFailedAttempt(?string $username = null): void {
    startSecureSession();
    $ip = portalClientIp();
    $userKey = trim((string)$username);
    if ($userKey !== '') {
        $_SESSION['login_lock_user'] = $userKey;
    } else {
        $userKey = (string)($_SESSION['login_lock_user'] ?? '');
    }

    $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;

    $path = portalLoginLockPath($ip, $userKey);
    $data = portalLoginLockRead($path);
    $now = time();
    if ($data['locked_until'] > $now) {
        $_SESSION['login_lockout'] = $data['locked_until'];
        return;
    }
    $attempts = (int)$data['attempts'] + 1;
    $lockedUntil = 0;
    if ($attempts >= 5) {
        $lockedUntil = $now + 900; // 15 minutes
        $_SESSION['login_lockout'] = $lockedUntil;
        $attempts = 0;
    } elseif ($_SESSION['login_attempts'] >= 5) {
        // Session backup if file write fails
        $_SESSION['login_lockout'] = $now + 900;
    }
    portalLoginLockWrite($path, [
        'attempts' => $attempts,
        'locked_until' => $lockedUntil,
    ]);
}

function clearLoginAttempts(?string $username = null): void {
    startSecureSession();
    $ip = portalClientIp();
    $userKey = trim((string)($username ?? ($_SESSION['login_lock_user'] ?? '')));
    $path = portalLoginLockPath($ip, $userKey);
    if (is_file($path)) {
        @unlink($path);
    }
    unset($_SESSION['login_attempts'], $_SESSION['login_lockout'], $_SESSION['login_lock_user']);
}

/** Seconds remaining on active lockout (0 if unlocked). */
function loginLockoutSecondsRemaining(?string $username = null): int
{
    startSecureSession();
    $now = time();
    $until = 0;
    if (isset($_SESSION['login_lockout'])) {
        $until = max($until, (int)$_SESSION['login_lockout']);
    }
    $ip = portalClientIp();
    $userKey = $username !== null ? $username : (string)($_SESSION['login_lock_user'] ?? '');
    $data = portalLoginLockRead(portalLoginLockPath($ip, $userKey));
    $until = max($until, (int)$data['locked_until']);
    return $until > $now ? ($until - $now) : 0;
}

/**
 * Map DB role to dashboard URL.
 */
function getDashboardURL(string $role): string {
    $map = [
        'Admin'      => '/admin/',
        'DLC Office' => '/dlc/',
        'ATC CENTER' => '/atc/',
        'Training'   => '/training/',
    ];
    return $map[$role] ?? '/index.php';
}

/**
 * Map DB role to display name.
 */
function getRoleDisplayName(string $role): string {
    $map = [
        'Admin'      => 'Head Office',
        'DLC Office' => 'DLC Login',
        'ATC CENTER' => 'ATC Login',
        'Training'   => 'Training Login',
    ];
    return $map[$role] ?? $role;
}
