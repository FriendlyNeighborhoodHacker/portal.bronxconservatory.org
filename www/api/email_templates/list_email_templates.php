<?php
declare(strict_types=1);
// GET /api/email_templates/list_email_templates.php — The emails whose wording staff can edit, with when each is sent.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['email_templates' => array_map(fn(array $t) => array_diff_key(ApiSerialize::emailTemplate($t), ['body_markdown' => 1]), EmailTemplateManagement::listTemplates())];
});
