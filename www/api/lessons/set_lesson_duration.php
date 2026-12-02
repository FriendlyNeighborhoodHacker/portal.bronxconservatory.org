<?php
declare(strict_types=1);
// POST /api/lessons/set_lesson_duration.php — Change how long one lesson runs, for that week only.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    LessonManagement::setLessonDuration($ctx, $p['id'], $p['duration_minutes']);
    return ['lesson' => ApiSerialize::lesson(LessonManagement::getLesson($p['id']))];
});
