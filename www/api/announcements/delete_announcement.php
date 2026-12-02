<?php
declare(strict_types=1);
// POST /api/announcements/delete_announcement.php — Delete an announcement.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::need(AnnouncementManagement::find($p['id']), 'Announcement');
    AnnouncementManagement::delete($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id']];
});
