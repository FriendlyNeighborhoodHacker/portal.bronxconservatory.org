<?php
declare(strict_types=1);
// POST /api/lessons/cancel_lesson.php — Call one lesson off.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $before = ApiViews::need(LessonManagement::getLesson($p['id']), 'Lesson');
    if (LessonManagement::isCancelled($before)) {
        throw new InvalidArgumentException('This lesson was already cancelled.');
    }
    LessonManagement::cancelLesson($ctx, $p['id'], $p['reason'], $p['rebookable'] ?? null);
    $lesson = LessonManagement::getLesson($p['id']);
    return ['lesson' => ApiSerialize::lesson($lesson),
            'makeup_credits_now' => (int)LessonManagement::makeupCreditsForStudent((int)$lesson['student_user_id'], (int)$lesson['semester_id'])['credits']];
});
