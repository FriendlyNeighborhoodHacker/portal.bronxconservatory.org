<?php
declare(strict_types=1);
// POST /api/semesters/remove_location_teacher_day.php — Remove a teacher's assignment to a location on one weekday.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    SemesterManagement::removeLocationTeacherDay($ctx, $p['semester_id'], $p['location_id'], $p['teacher_user_id'], $p['day_of_week']);
    return ['assignments' => ApiSerialize::list(SemesterManagement::locationTeacherDaysForTeacher($p['semester_id'], $p['teacher_user_id']), [ApiSerialize::class, 'locationTeacher'])];
});
