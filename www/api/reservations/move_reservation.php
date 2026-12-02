<?php
declare(strict_types=1);
// POST /api/reservations/move_reservation.php — Move a standing reservation to another time, day, teacher or location.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $before = ApiViews::need(ReservationManagement::findReservation($p['id']), 'Reservation');
    $fields = array_filter(Api::only($p, ['teacher_user_id', 'location_id', 'day_of_week', 'start_time']), fn($v) => $v !== null && $v !== '');
    if (!$fields) {
        throw new ApiException('bad_request', 'Say where to move it: teacher_user_id, location_id, day_of_week and/or start_time.');
    }
    ReservationManagement::updateReservation($ctx, $p['id'], $fields);
    $dayChanged = isset($fields['day_of_week']) && $fields['day_of_week'] !== (int)$before['day_of_week'];
    return ['reservation' => ApiSerialize::reservation(ReservationManagement::findReservation($p['id'])),
            'future_lessons' => $before['status'] !== 'confirmed' ? 'none yet (not confirmed)'
                : ($dayChanged ? 'regenerated on the new day; what was recorded on the old ones is gone' : 'retimed in place, keeping their notes')];
});
