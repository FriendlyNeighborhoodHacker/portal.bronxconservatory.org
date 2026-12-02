<?php
declare(strict_types=1);
// POST /api/lessons/set_lesson_substitute.php — Name a substitute teacher for one lesson, or leave teacher_user_id empty to give it back to its own teacher.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    LessonManagement::setSubstituteTeacher($ctx, $p['id'], $p['teacher_user_id'] ?? null);
    return ['lesson' => ApiSerialize::lesson(LessonManagement::getLesson($p['id']))];
});
