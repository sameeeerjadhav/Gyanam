<?php
/**
 * Gyanam Portal — Authentication Handler
 * Handles POST login, CSRF validation, rate limiting, and secure session setup.
 * Passwords: bcrypt only going forward; legacy plaintext upgraded on successful login.
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/exam_integration.php';

startSecureSession();

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/index.php');
}

// CSRF validation
$csrfToken = $_POST['csrf_token'] ?? '';
if (!validateCSRFToken($csrfToken)) {
    $_SESSION['login_error'] = 'Invalid request. Please try again.';
    redirect('/index.php');
}

// Sanitize input early (needed for lockout key)
$username = trim($_POST['username'] ?? '');
$password = (string)($_POST['password'] ?? ''); // do not trim passwords
$role     = trim($_POST['role'] ?? '');

// Rate limiting (IP + username)
if (isLoginLocked($username)) {
    $secs = loginLockoutSecondsRemaining($username);
    $mins = max(1, (int)ceil($secs / 60));
    $_SESSION['login_error'] = 'Too many failed attempts. Please wait ' . $mins . ' minute' . ($mins === 1 ? '' : 's') . ' and try again.';
    redirect('/index.php');
}

// Validate input
$validRoles = ['Admin', 'DLC Office', 'ATC CENTER', 'Training'];
if ($username === '' || $password === '' || !in_array($role, $validRoles, true)) {
    $_SESSION['login_error'] = 'Please fill in all fields and select a role.';
    redirect('/index.php');
}

try {
    $pdo = getDBConnection();
    // Try with profile_photo first, fall back without it if column doesn't exist
    try {
        $stmt = $pdo->prepare('SELECT id, username, password, role, name, email, mobile, profile_photo, dlc_id, atc_id FROM users WHERE username = ? AND role = ? LIMIT 1');
        $stmt->execute([$username, $role]);
        $user = $stmt->fetch();
    } catch (PDOException $e) {
        // profile_photo column might not exist yet
        $stmt = $pdo->prepare('SELECT id, username, password, role, name, email, mobile, dlc_id, atc_id FROM users WHERE username = ? AND role = ? LIMIT 1');
        $stmt->execute([$username, $role]);
        $user = $stmt->fetch();
    }

    if (!$user) {
        recordFailedAttempt($username);
        $_SESSION['login_error'] = 'Invalid username, password, or role.';
        redirect('/index.php');
    }

    $stored = (string)($user['password'] ?? '');
    if (!portalPasswordVerify($password, $stored)) {
        recordFailedAttempt($username);
        $_SESSION['login_error'] = 'Invalid username, password, or role.';
        redirect('/index.php');
    }

    // Upgrade legacy plaintext / outdated hashes to bcrypt immediately.
    if (portalPasswordNeedsRehash($stored)) {
        try {
            $newHash = portalPasswordHash($password);
            $up = $pdo->prepare('UPDATE users SET password = ? WHERE id = ? LIMIT 1');
            $up->execute([$newHash, (int)$user['id']]);
            // Keep ATC credential mirror in sync when present (store hash, not plaintext).
            if (($user['role'] ?? '') === 'ATC CENTER' && !empty($user['atc_id'])) {
                try {
                    $pdo->prepare('UPDATE atc_centers SET login_password = ? WHERE id = ? LIMIT 1')
                        ->execute([$newHash, (int)$user['atc_id']]);
                } catch (Throwable $e) {
                    // Non-fatal
                }
            }
        } catch (Throwable $e) {
            error_log('[login] password rehash failed for user ' . (int)$user['id'] . ': ' . $e->getMessage());
        }
    }

    // Success — regenerate session ID to prevent fixation
    session_regenerate_id(true);
    clearLoginAttempts($username);

    // Clear CSRF token so a new one is generated
    unset($_SESSION['csrf_token']);

    // Store user data in session
    $_SESSION['user_id']       = $user['id'];
    $_SESSION['username']      = $user['username'];
    $_SESSION['user_role']     = $user['role'];
    $_SESSION['user_name']     = $user['name'] ?? $user['username'];
    $_SESSION['user_email']    = $user['email'];
    $_SESSION['user_mobile']   = $user['mobile'];
    $_SESSION['user_photo']    = $user['profile_photo'] ?? null;
    $_SESSION['dlc_id']        = $user['dlc_id'];
    $_SESSION['atc_id']        = $user['atc_id'];
    $_SESSION['login_time']    = time();

    try {
        if (function_exists('syncATCCentresToExamPortalIfDue') && isset($pdo) && $pdo instanceof PDO) {
            syncATCCentresToExamPortalIfDue($pdo, 0);
        }
    } catch (Throwable $e) {
        error_log('[login] ATC course sync: ' . $e->getMessage());
    }

    // Redirect to appropriate dashboard
    redirect(getDashboardURL($user['role']));

} catch (PDOException $e) {
    error_log('Login Error: ' . $e->getMessage());
    $_SESSION['login_error'] = 'A system error occurred. Please try again.';
    redirect('/index.php');
}
