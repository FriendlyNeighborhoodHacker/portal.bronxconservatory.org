<?php
declare(strict_types=1);
// POST /api/semesters/add_location_teacher_day.php — Assign a teacher to a location on one weekday of a semester, optionally with a room.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needTeacher($p['teacher_user_id']);
    SemesterManagement::addLocationTeacherDay($ctx, $p['semester_id'], $p['location_id'], $p['teacher_user_id'], $p['day_of_week']);
    if (($p['room'] ?? '') !== '') {
        SemesterManagement::setLocationTeacherRoom($ctx, $p['semester_id'], $p['location_id'], $p['teacher_user_id'], $p['day_of_week'], $p['room']);
    }
    return ['assignments' => ApiSerialize::list(SemesterManagement::locationTeacherDaysForTeacher($p['semester_id'], $p['teacher_user_id']), [ApiSerialize::class, 'locationTeacher'])];
});
