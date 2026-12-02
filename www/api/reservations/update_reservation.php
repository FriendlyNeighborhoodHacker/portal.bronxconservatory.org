<?php
declare(strict_types=1);
// POST /api/reservations/update_reservation.php — Change a reservation's lesson length or first lesson date.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $reservation = ApiViews::need(ReservationManagement::findReservation($p['id']), 'Reservation');
    $newDuration = $p['duration_minutes'] ?? null;
    if ($newDuration !== null && $newDuration !== (int)$reservation['duration_minutes'] && $reservation['status'] === 'confirmed') {
        throw new InvalidArgumentException('This reservation is confirmed, so changing its lesson length moves money: use preview_duration_change and change_reservation_duration.');
    }
    // The first lesson date goes first, as on the site: a later confirmation then generates lessons from it.
    if (array_key_exists('first_lesson_date', $p)) {
        ReservationManagement::setFirstLessonDate($ctx, $p['id'], $p['first_lesson_date']);
    }
    if ($newDuration !== null && $newDuration !== (int)$reservation['duration_minutes']) {
        ReservationManagement::updateReservation($ctx, $p['id'], ['duration_minutes' => $newDuration]);
    }
    return ['reservation' => ApiSerialize::reservation(ReservationManagement::findReservation($p['id']))];
});
