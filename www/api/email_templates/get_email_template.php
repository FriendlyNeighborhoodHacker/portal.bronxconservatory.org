<?php
declare(strict_types=1);
// GET /api/email_templates/get_email_template.php — One email template: subject, body (markdown) and the {{variables}} it may use.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['email_template' => ApiSerialize::emailTemplate(ApiViews::need(EmailTemplateManagement::find($p['key']), 'Email template'))];
});
