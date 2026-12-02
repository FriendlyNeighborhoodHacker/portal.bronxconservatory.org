<?php
declare(strict_types=1);
// POST /api/semesters/set_location_weekdays.php — Replace the weekdays one location holds classes on in a semester, with that day's hours.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::need(LocationManagement::find($p['location_id']), 'Location');
    if (!in_array($p['location_id'], array_map('intval', array_column(SemesterManagement::activeLocations($p['semester_id']), 'id')), true)) {
        throw new InvalidArgumentException('That location is not active this semester. Add it with set_semester_locations first.');
    }
    $days = [];
    foreach ($p['days'] as $day) {
        if (!is_array($day) || !isset($day['day_of_week'], $day['start_time'], $day['end_time'])) {
            throw new ApiException('bad_request', 'Each entry of days needs day_of_week, start_time and end_time.');
        }
        $days[] = [(int)$day['day_of_week'], (string)$day['start_time'], (string)$day['end_time']];
    }
    SemesterManagement::setLocationWeekdays($ctx, $p['semester_id'], $p['location_id'], $days);
    return ['class_days' => ApiSerialize::list(SemesterManagement::locationWeekdays($p['semester_id'], $p['location_id']), [ApiSerialize::class, 'locationWeekday'])];
});
