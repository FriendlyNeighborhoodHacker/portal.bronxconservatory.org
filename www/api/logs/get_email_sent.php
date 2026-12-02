<?php
declare(strict_types=1);
// GET /api/logs/get_email_sent.php — One logged email with its body.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['email' => ApiSerialize::emailSent(ApiViews::need(EmailLog::find($p['id']), 'Email'), true)];
});
