<?php
declare(strict_types=1);
// POST /api/lessons/set_lesson_location.php — Hold one lesson at another location, for that week only.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    LessonManagement::setLocationOverride($ctx, $p['id'], $p['location_id'] ?? null);
    return ['lesson' => ApiSerialize::lesson(LessonManagement::getLesson($p['id']))];
});
