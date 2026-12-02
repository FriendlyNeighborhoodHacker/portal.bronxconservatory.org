<?php
declare(strict_types=1);
// GET /api/announcements/list_announcements.php — Announcements shown on everyone's home page while valid_until has not passed.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $rows = ($ctx->admin && empty($p['active_only'])) ? AnnouncementManagement::listAll() : AnnouncementManagement::listActive(100);
    return ['announcements' => ApiSerialize::list($rows, [ApiSerialize::class, 'announcement'])];
});
