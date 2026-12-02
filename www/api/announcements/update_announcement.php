<?php
declare(strict_types=1);
// POST /api/announcements/update_announcement.php — Change an announcement's title, text or last day.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $current = ApiViews::need(AnnouncementManagement::find($p['id']), 'Announcement');
    AnnouncementManagement::update($ctx, $p['id'],
        ($p['title'] ?? '') !== '' ? $p['title'] : (string)$current['title'],
        ($p['body'] ?? '') !== '' ? $p['body'] : (string)$current['body'],
        $p['valid_until'] ?? (string)$current['valid_until']);
    return ['announcement' => ApiSerialize::announcement(AnnouncementManagement::find($p['id']))];
});
