<?php
declare(strict_types=1);
// POST /api/hold_blocks/create_hold_block_reservation.php — Hold a teacher's weekly slot for something other than a lesson, for the whole semester.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needTeacher($p['teacher_user_id']);
    $id = HoldBlockManagement::createHoldBlockReservation($ctx, [
        'semester_id' => $p['semester_id'], 'teacher_user_id' => $p['teacher_user_id'], 'location_id' => $p['location_id'],
        'day_of_week' => $p['day_of_week'], 'start_time' => $p['start_time'], 'duration_minutes' => $p['duration_minutes'],
        'title' => $p['title'], 'block_type' => ($p['block_type'] ?? '') !== '' ? $p['block_type'] : 'hold',
    ]);
    return ['hold_block_reservation' => ApiSerialize::holdBlockReservation(HoldBlockManagement::findHoldBlockReservation($id))];
});
