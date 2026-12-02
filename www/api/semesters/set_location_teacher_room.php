<?php
declare(strict_types=1);
// POST /api/semesters/set_location_teacher_room.php — Set or clear the room a teacher uses at a location on a weekday (at an online location, their meeting link).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if (!SemesterManagement::isTeacherAtLocation($p['semester_id'], $p['location_id'], $p['teacher_user_id'], $p['day_of_week'])) {
        throw new NotFoundException('That teacher is not assigned to that location on that day this semester.');
    }
    SemesterManagement::setLocationTeacherRoom($ctx, $p['semester_id'], $p['location_id'], $p['teacher_user_id'], $p['day_of_week'], $p['room'] ?? '');
    return ['assignments' => ApiSerialize::list(SemesterManagement::locationTeacherDaysForTeacher($p['semester_id'], $p['teacher_user_id']), [ApiSerialize::class, 'locationTeacher'])];
});
