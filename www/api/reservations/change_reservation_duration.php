<?php
declare(strict_types=1);
// POST /api/reservations/change_reservation_duration.php — Change a CONFIRMED reservation's lesson length: resizes its future lessons, credits refund_cents and charges new_charge_cents.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ReservationManagement::changeConfirmedDuration($ctx, $p['id'], $p['duration_minutes'], $p['refund_cents'], $p['new_charge_cents']);
    $reservation = ReservationManagement::findReservation($p['id']);
    return ['reservation' => ApiSerialize::reservation($reservation),
            'posted' => ['refund_cents' => $p['refund_cents'], 'new_charge_cents' => $p['new_charge_cents']],
            'student_balance_cents' => Billing::balanceForStudentCents((int)$reservation['student_user_id'])];
});
