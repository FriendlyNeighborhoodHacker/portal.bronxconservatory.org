<?php
// POST from admin/api_tokens.php: a developer revokes any API token.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ApiTokens.php';
Application::init();
require_developer();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /admin/api_tokens.php');
    exit;
}
require_csrf();

try {
    ApiTokens::revoke(UserContext::getLoggedInUserContext(), (int)($_POST['id'] ?? 0));
    $_SESSION['success'] = 'Token revoked.';
} catch (\Throwable $e) {
    $_SESSION['error'] = $e->getMessage();
}
header('Location: /admin/api_tokens.php');
exit;
