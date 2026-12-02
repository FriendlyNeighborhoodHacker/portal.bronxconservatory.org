<?php
declare(strict_types=1);
// POST /api/announcements/create_announcement.php — Post an announcement on every family's, teacher's and student's home page until valid_until.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $id = AnnouncementManagement::create($ctx, $p['title'], $p['body'], $p['valid_until']);
    return ['announcement' => ApiSerialize::announcement(AnnouncementManagement::find($id))];
});
