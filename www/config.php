<?php
// Main configuration for the BCM Family Portal
require_once __DIR__ . '/config.local.php';
require_once __DIR__ . '/lib/session_path.php';
require_once __DIR__ . '/lib/UserContext.php';
require_once __DIR__ . '/lib/Exceptions.php';

// Start session if not already started. API requests (www/api/, www/mcp/)
// authenticate with a token, not a cookie, and must not create a session per
// call; they define BCM_API_REQUEST before loading this file.
if (!defined('BCM_API_REQUEST') && session_status() === PHP_SESSION_NONE) {
    app_prepare_session_save_path();
    session_start();
}

// Bootstrap UserContext from session
UserContext::bootstrapFromSession();

// Database connection. Unit tests inject a connection to a test database via
// set_pdo_for_testing(); everything (including the lib classes) flows through here.
function set_pdo_for_testing(?PDO $override): void {
    $GLOBALS['__pdo_override_for_testing'] = $override;
}

function pdo(): PDO {
    if (!empty($GLOBALS['__pdo_override_for_testing'])) {
        return $GLOBALS['__pdo_override_for_testing'];
    }
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    }
    return $pdo;
}

// CSRF token functions
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function require_csrf(): void {
    $token = $_POST['csrf'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        die('CSRF token mismatch');
    }
}

// Remember me token functions
function create_remember_token(int $userId, string $passwordHash): ?string {
    if (!defined('REMEMBER_TOKEN_KEY') || REMEMBER_TOKEN_KEY === '') {
        return null;
    }
    
    $payload = $userId . ':' . substr($passwordHash, 0, 20);
    $signature = hash_hmac('sha256', $payload, REMEMBER_TOKEN_KEY);
    return base64_encode($payload . ':' . $signature);
}

function verify_remember_token(string $token): ?int {
    if (!defined('REMEMBER_TOKEN_KEY') || REMEMBER_TOKEN_KEY === '') {
        return null;
    }
    
    $decoded = base64_decode($token, true);
    if ($decoded === false) return null;
    
    $parts = explode(':', $decoded);
    if (count($parts) !== 3) return null;
    
    [$userId, $hashPrefix, $signature] = $parts;
    $payload = $userId . ':' . $hashPrefix;
    $expectedSignature = hash_hmac('sha256', $payload, REMEMBER_TOKEN_KEY);
    
    if (!hash_equals($expectedSignature, $signature)) {
        return null;
    }
    
    // Verify user exists and hash prefix matches
    require_once __DIR__ . '/lib/UserManagement.php';
    $row = UserManagement::findById((int)$userId);

    if (!$row || substr((string)$row['password_hash'], 0, 20) !== $hashPrefix) {
        return null;
    }

    return (int)$userId;
}

// Validate a user-supplied post-login redirect target: must be a relative path
// (leading single slash) and not point back at the login page. Returns '' if invalid.
function validate_relative_next_path($raw): string {
    if (!is_string($raw)) return '';
    $n = trim($raw);
    if ($n === '' || $n[0] !== '/' || strpos($n, '//') === 0) return '';
    if (strpos($n, '/login.php') === 0) return '';
    return $n;
}

// Establish the session for a freshly authenticated user (login, or auto-login
// after initial password setup). Also sets the remember-me cookie unless the
// user marked this as a public computer.
function establish_login_session(array $user, bool $isSuper = false, bool $publicComputer = false): void {
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$user['id'];
    $_SESSION['is_admin'] = !empty($user['is_admin']) ? 1 : 0;
    $_SESSION['is_super'] = $isSuper ? 1 : 0;
    $_SESSION['last_activity'] = time();
    $_SESSION['public_computer'] = $publicComputer ? 1 : 0;
    UserContext::set(new UserContext((int)$user['id'], !empty($user['is_admin']), $isSuper));

    if (!$publicComputer) {
        $rememberToken = create_remember_token((int)$user['id'], (string)$user['password_hash']);
        if ($rememberToken) {
            $expireTime = time() + (10 * 365 * 24 * 60 * 60); // 10 years
            setcookie('remember_token', $rememberToken, $expireTime, '/', '', true, true);
        }
    }
}

// Current user functions
function current_user(): ?array {
    require_once __DIR__ . '/lib/UserManagement.php';

    if (!empty($_SESSION['uid'])) {
        static $user = null;
        if ($user === null) {
            $row = UserManagement::findById((int)$_SESSION['uid']);
            // Soft-deleted users lose their session on the next request.
            $user = ($row && empty($row['is_deleted'])) ? $row : false;
        }
        return $user ?: null;
    }

    // Check remember me token
    if (!empty($_COOKIE['remember_token'])) {
        $userId = verify_remember_token($_COOKIE['remember_token']);
        if ($userId) {
            $user = UserManagement::findById($userId);
            if ($user && empty($user['is_deleted']) && !empty($user['email_verified_at'])) {
                // Auto-login from remember token
                session_regenerate_id(true);
                $_SESSION['uid'] = $user['id'];
                $_SESSION['is_admin'] = !empty($user['is_admin']) ? 1 : 0;
                $_SESSION['last_activity'] = time();
                UserContext::set(new UserContext((int)$user['id'], !empty($user['is_admin'])));
                return $user;
            }
        }
        // Invalid token, clear it
        setcookie('remember_token', '', time() - 3600, '/', '', true, true);
    }

    return null;
}

function require_login(): void {
    if (!current_user()) {
        $next = $_SERVER['REQUEST_URI'] ?? '';
        header('Location: /login.php' . ($next ? '?next=' . urlencode($next) : ''));
        exit;
    }
}

/**
 * End the request with a 403 and a way forward: a link to the login page that
 * comes back to this address (GET only — a form post cannot be replayed).
 * The usual cause is a session that timed out, or being signed in to an
 * account without the access.
 */
function deny_access(string $message, bool $signedIn): void {
    http_response_code(403);
    $isGet = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
    $next = $isGet ? (string)($_SERVER['REQUEST_URI'] ?? '') : '';
    $loginUrl = '/login.php' . ($next !== '' ? '?next=' . urlencode($next) : '');
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . $e($message) . '</title><link rel="stylesheet" href="/styles.css"></head>'
        . '<body class="minimal"><div style="max-width:520px;margin:60px auto;padding:0 16px;text-align:center;">'
        . '<h1>' . $e($message) . '</h1>'
        . ($signedIn
            ? '<p>The account you are signed in with does not have access to this page.</p>'
                . '<p><a class="button" href="/">Go to your home page</a> '
                . '<a class="button" href="/logout.php">Log out</a></p>'
                . '<p class="small">To use a different account, log out and then log in again.</p>'
            : '<p>You are not signed in — your session may have timed out.</p>'
                . '<p><a class="button primary" href="' . $e($loginUrl) . '">Log in</a></p>')
        . '</div></body></html>';
    exit;
}

function require_admin(): void {
    $user = current_user();
    if (!$user || empty($user['is_admin'])) {
        deny_access('Admin access required', (bool)$user);
    }
}

// The Maintenance section (migrations, activity log, email log) is for admins
// who are also flagged as developers.
function is_developer(): bool {
    $user = current_user();
    if (!$user || empty($user['is_admin'])) {
        return false;
    }
    // On an install where the is_developer migration hasn't run yet the column
    // doesn't exist, so every admin counts as a developer — otherwise the
    // Maintenance section that applies that very migration is unreachable.
    if (!array_key_exists('is_developer', $user)) {
        return true;
    }
    return !empty($user['is_developer']);
}

function require_developer(): void {
    if (!is_developer()) {
        deny_access('Developer access required', (bool)current_user());
    }
}

// Dev-only impersonation ("login as user"). When impersonator_uid is present in
// the session, the normal login keys (uid, is_admin) describe the impersonated
// user and impersonator_uid holds the real developer's id.
function impersonator_id(): ?int {
    return !empty($_SESSION['impersonator_uid']) ? (int)$_SESSION['impersonator_uid'] : null;
}

function impersonator_name(): string {
    return (string)($_SESSION['impersonator_name'] ?? '');
}

// End impersonation and restore the stored impersonator's login. Returns true
// on success; on failure (impersonator deleted or no longer an admin developer)
// the session is destroyed — never restore privileges from stale session data.
function end_impersonation_and_restore(): bool {
    require_once __DIR__ . '/lib/UserManagement.php';
    require_once __DIR__ . '/lib/ActivityLog.php';

    $impId = impersonator_id();
    if (!$impId) {
        return false;
    }

    $imp = UserManagement::findById($impId);
    $impIsDeveloper = $imp
        && (!array_key_exists('is_developer', $imp) || !empty($imp['is_developer']));
    if (!$imp || !empty($imp['is_deleted']) || empty($imp['is_admin']) || !$impIsDeveloper) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        return false;
    }

    ActivityLog::log(new UserContext((int)$imp['id'], true), 'user.impersonate_end', [
        'impersonator_user_id' => (int)$imp['id'],
        'target_user_id' => (int)($_SESSION['uid'] ?? 0),
    ]);

    unset($_SESSION['impersonator_uid'], $_SESSION['impersonator_name']);
    $_SESSION['uid'] = (int)$imp['id'];
    $_SESSION['is_admin'] = 1;
    $_SESSION['is_super'] = 0;
    return true;
}
