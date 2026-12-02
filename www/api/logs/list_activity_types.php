<?php
declare(strict_types=1);
// GET /api/logs/list_activity_types.php — Every kind of action that appears in the activity log.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['action_types' => ActivityLog::distinctActionTypes()];
});
