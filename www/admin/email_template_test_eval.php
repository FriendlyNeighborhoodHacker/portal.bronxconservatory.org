<?php
// POST: send the saved template, filled in with example answers, to the
// signed-in admin — the only way to see what it really looks like in a mail
// client.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/EmailTemplateManagement.php';
Application::init();
require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /admin/email_templates.php');
    exit;
}
require_csrf();

$key = (string)($_POST['template_key'] ?? '');
try {
    $to = EmailTemplateManagement::sendTest(UserContext::getLoggedInUserContext(), $key);
    $_SESSION['email_template_flash'] = 'Test sent to ' . $to . '.';
} catch (\Throwable $e) {
    $_SESSION['email_template_flash_error'] = $e->getMessage();
}

header('Location: /admin/email_template.php?key=' . urlencode($key));
exit;
