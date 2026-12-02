<?php
declare(strict_types=1);
// POST /api/lessons/move_lesson.php — Move one lesson to another date and/or time, for that week only; the standing reservation is untouched.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $lesson = ApiViews::need(LessonManagement::getLesson($p['id']), 'Lesson');
    if (($p['date'] ?? null) === null && ($p['start_time'] ?? null) === null) {
        throw new ApiException('bad_request', 'Say when to move it to: date and/or start_time.');
    }
    $date = $p['date'] ?? substr((string)$lesson['start_datetime'], 0, 10);
    $time = $p['start_time'] ?? substr((string)$lesson['start_datetime'], 11, 5);
    LessonManagement::moveLesson($ctx, $p['id'], $date . ' ' . $time . ':00');
    return ['lesson' => ApiSerialize::lesson(LessonManagement::getLesson($p['id']))];
});
