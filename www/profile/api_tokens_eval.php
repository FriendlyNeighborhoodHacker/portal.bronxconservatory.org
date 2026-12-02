<?php
// POST from profile/api_tokens.php: make, renew or revoke one of your own API
// tokens. A new token is handed to the page once, through the session.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ApiTokens.php';
Application::init();
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /profile/api_tokens.php');
    exit;
}
require_csrf();

$ctx = UserContext::getLoggedInUserContext();
$action = (string)($_POST['action'] ?? '');
try {
    if ($action === 'create') {
        $kind = (string)($_POST['kind'] ?? 'header') === 'url' ? 'url' : 'header';
        // Read only unless full access is chosen on purpose.
        $scopes = (string)($_POST['access'] ?? 'read') === 'full' ? '*' : (!empty($_POST['sql']) ? 'read sql:read' : 'read');
        $days = (int)($_POST['days'] ?? 30);
        $expires = $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
        $name = (string)($_POST['name'] ?? '');
        $made = ApiTokens::create($ctx, $name, $kind, $scopes, $expires);
        $_SESSION['api_token_new'] = ['token' => $made['token'], 'kind' => $kind, 'name' => trim($name)];
        $_SESSION['success'] = 'Token made.';
    } elseif ($action === 'renew') {
        $old = ApiTokens::find((int)($_POST['id'] ?? 0));
        $made = ApiTokens::renew($ctx, (int)($_POST['id'] ?? 0));
        $_SESSION['api_token_new'] = ['token' => $made['token'], 'kind' => (string)($old['kind'] ?? 'header'), 'name' => (string)($old['name'] ?? '')];
        $_SESSION['success'] = 'Token renewed. The old one no longer works.';
    } elseif ($action === 'revoke') {
        ApiTokens::revoke($ctx, (int)($_POST['id'] ?? 0));
        $_SESSION['success'] = 'Token revoked.';
    } else {
        throw new InvalidArgumentException('Unknown action.');
    }
} catch (\Throwable $e) {
    $_SESSION['error'] = $e->getMessage();
    if ($action === 'create') {
        // Back to the form with what was typed.
        $_SESSION['api_token_old'] = [
            'name' => (string)($_POST['name'] ?? ''), 'access' => (string)($_POST['access'] ?? 'read'), 'sql' => !empty($_POST['sql']),
            'kind' => (string)($_POST['kind'] ?? 'header'), 'days' => (int)($_POST['days'] ?? 30),
        ];
    }
}
header('Location: /profile/api_tokens.php');
exit;
