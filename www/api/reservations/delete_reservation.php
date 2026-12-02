<?php
declare(strict_types=1);
// POST /api/reservations/delete_reservation.php — Delete a reservation: it leaves the schedule and its FUTURE lessons are removed; past lessons stay as the record.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $reservation = ApiViews::need(ReservationManagement::findReservation($p['id']), 'Reservation');
    $review = ReservationManagement::deleteReservationReviewed($ctx, $p['id'], $p['expected_total_cents']);
    return ['deleted' => true, 'id' => $p['id'],
            'posted' => ['kind' => $review['kind'], 'total_cents' => $review['total_cents'], 'lines' => array_values(array_filter($review['lines'], fn(array $l): bool => !empty($l['will_post'])))],
            'student_balance_cents' => Billing::balanceForStudentCents((int)$reservation['student_user_id'])];
});
