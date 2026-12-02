<?php
declare(strict_types=1);
// POST /api/reservations/set_reservation_status.php — Change a reservation's status.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $review = ReservationManagement::setStatusReviewed($ctx, $p['id'], $p['status'], $p['expected_total_cents'],
        ['include_installment_fee' => !empty($p['include_installment_fee'])]);
    $reservation = ReservationManagement::findReservation($p['id']);
    return ['reservation' => ApiSerialize::reservation($reservation),
            'posted' => ['kind' => $review['kind'], 'total_cents' => $review['total_cents'], 'lines' => array_values(array_filter($review['lines'], fn(array $l): bool => !empty($l['will_post'])))],
            'lesson_counts' => Billing::lessonsUsedAndRemaining($p['id'], (int)$reservation['semester_id']),
            'student_balance_cents' => Billing::balanceForStudentCents((int)$reservation['student_user_id'])];
});
