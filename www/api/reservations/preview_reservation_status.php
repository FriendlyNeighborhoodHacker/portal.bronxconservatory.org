<?php
declare(strict_types=1);
// GET /api/reservations/preview_reservation_status.php — What changing a reservation's status would post to the student's ledger, line by line: confirming posts the semester's charges (registration, lesso...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['review' => ApiViews::review(ReservationManagement::statusChangeReview($p['id'], $p['status'], !empty($p['include_installment_fee'])))];
});
