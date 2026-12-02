<?php
declare(strict_types=1);
// GET /api/logs/list_activity.php — The activity log, newest first: every write and login, who did it, and how it arrived (via: web, api, mcp, cron) with the token used.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $filters = Api::only($p, ['user_id', 'action_type', 'via', 'since', 'until']);
    return ['activity' => ApiSerialize::list(ActivityLog::list($filters, $p['limit'], $p['offset']), [ApiSerialize::class, 'activity']),
            'total' => ActivityLog::count($filters)];
});
