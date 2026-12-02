<?php
declare(strict_types=1);
// POST /api/lessons/create_lesson.php — Book a single one-off lesson on a date, with no weekly reservation behind it: a make-up, an extra lesson, a trial.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['student_user_id']);
    ApiViews::needTeacher($p['teacher_user_id']);
    ApiViews::need(LocationManagement::find($p['location_id']), 'Location');
    $id = LessonManagement::createAdHocLesson($ctx, [
        'semester_id' => $p['semester_id'], 'teacher_user_id' => $p['teacher_user_id'], 'student_user_id' => $p['student_user_id'],
        'location_id' => $p['location_id'], 'start_datetime' => $p['date'] . ' ' . $p['start_time'] . ':00',
        'duration_minutes' => $p['duration_minutes'] ?? 30, 'adhoc_reason' => $p['reason'], 'adhoc_note' => $p['note'] ?? '',
    ]);
    return ['lesson' => ApiSerialize::lesson(LessonManagement::getLesson($id)),
            'makeup_credits_now' => (int)LessonManagement::makeupCreditsForStudent($p['student_user_id'], $p['semester_id'])['credits']];
});
