<?php
declare(strict_types=1);
// GET /api/reservations/preview_reservation_delete.php — What deleting a reservation would credit back to the student: reversal credits for a confirmed one (or why none), nothing otherwise.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['review' => ApiViews::review(ReservationManagement::deleteReview($p['id']))];
});
