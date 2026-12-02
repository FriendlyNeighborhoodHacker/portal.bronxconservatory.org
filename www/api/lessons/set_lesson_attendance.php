<?php
declare(strict_types=1);
// POST /api/lessons/set_lesson_attendance.php — Mark a lesson attended (1), missed (0), or unmarked (leave attended empty).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    LessonManagement::markAttendance($ctx, $p['id'], $p['attended'] ?? null);
    return ['lesson' => ApiSerialize::lesson(LessonManagement::getLesson($p['id']))];
});
