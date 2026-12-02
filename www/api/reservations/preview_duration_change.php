<?php
declare(strict_types=1);
// GET /api/reservations/preview_duration_change.php — For a CONFIRMED reservation: the refund and the new charge that changing its lesson length would post by default, with the lessons used and remaini...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $review = ReservationManagement::durationChangeReview($p['id'], $p['duration_minutes']);
    return ['review' => $review + ['student_balance_before_cents' => Billing::balanceForStudentCents((int)$review['student_user_id'])]];
});
