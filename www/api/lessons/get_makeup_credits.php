<?php
declare(strict_types=1);
// GET /api/lessons/get_makeup_credits.php — A student's make-up credits for a semester (lessons they are owed that are no longer on the calendar), how the number is worked out, their cancelle...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['student_user_id']);
    StudentTeacherManagement::assertCanViewStudent($ctx, $p['student_user_id']);
    $credits = LessonManagement::makeupCreditsForStudent($p['student_user_id'], $p['semester_id']);
    return [
        'student_user_id' => $p['student_user_id'], 'semester_id' => $p['semester_id'],
        'credits' => (int)$credits['credits'],
        // credits = entitled - on_calendar - cancelled_not_rebookable (and none without a cancellation)
        'entitled' => (int)$credits['entitled'], 'on_calendar' => (int)$credits['on_calendar'],
        'cancelled_rebookable' => (int)$credits['rebookable'], 'cancelled_not_rebookable' => (int)$credits['not_rebookable'],
        'cancelled_lessons' => array_map(fn(array $l) => [
            'id' => (int)$l['id'], 'starts_at' => ApiSerialize::datetime((string)$l['start_datetime']), 'lesson_number' => (int)$l['lesson_number'],
            'cancelled_at' => ApiSerialize::datetime($l['cancelled_at']), 'cancel_reason' => $l['cancel_reason'],
            'cancel_reason_label' => LessonManagement::cancelReasonLabel($l['cancel_reason']),
            'rebookable' => $l['cancel_rebookable'] === null ? null : (bool)$l['cancel_rebookable'],
        ], $credits['cancelled']),
        'one_off_lessons' => array_map(fn(array $l) => [
            'id' => (int)$l['id'], 'starts_at' => ApiSerialize::datetime((string)$l['start_datetime']), 'duration_minutes' => (int)$l['duration_minutes'],
            'reason' => $l['adhoc_reason'], 'reason_label' => LessonManagement::adhocReasonLabel($l['adhoc_reason']), 'note' => $l['adhoc_note'],
            'is_cancelled' => $l['cancelled_at'] !== null, 'teacher_name' => ApiSerialize::name($l, 'teacher_'), 'added_by_name' => ApiSerialize::name($l, 'created_by_'),
        ], LessonManagement::adHocLessonsForStudent($p['student_user_id'], $p['semester_id'])),
    ];
});
