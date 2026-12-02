<?php
declare(strict_types=1);
// GET /api/semesters/list_location_teachers.php — Which teachers teach at which location on which day in a semester (the columns of the schedule grid), each with its room (at an online location, th...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $out = [];
    // One row per (location, teacher, day): ask day by day, since without a day the query folds a teacher's days together.
    foreach (isset($p['day_of_week']) ? [$p['day_of_week']] : range(0, 6) as $day) {
        foreach (SemesterManagement::locationTeachers($p['semester_id'], $day) as $row) {
            $out[] = ApiSerialize::locationTeacher($row);
        }
    }
    return ['semester_id' => $p['semester_id'], 'assignments' => $out];
});
