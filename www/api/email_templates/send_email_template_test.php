<?php
declare(strict_types=1);
// POST /api/email_templates/send_email_template_test.php — Send a test of a template, filled with sample answers, to the address of the account this token acts as, and nobody else.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['sent_to' => EmailTemplateManagement::sendTest($ctx, $p['key'])];
});
