<?php
declare(strict_types=1);
// GET /api/schedule/list_open_slots.php — Where a weekly lesson of duration_minutes could go in a semester: for each teacher, location and day, the stretches of that day in which the teache...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if ($p['duration_minutes'] <= 0 || $p['duration_minutes'] > 240) {
        throw new ApiException('bad_request', 'duration_minutes must be between 1 and 240.');
    }
    $rows = ScheduleGridData::openSlots($p['semester_id'], $p['duration_minutes'], Api::only($p, ['teacher_user_id', 'location_id', 'day_of_week', 'instrument_id']));
    return ['semester_id' => $p['semester_id'], 'duration_minutes' => $p['duration_minutes'],
            'open' => array_map(fn(array $row) => $row + ['day_name' => ApiSerialize::dayName($row['day_of_week'])], $rows)];
});
