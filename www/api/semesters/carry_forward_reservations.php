<?php
declare(strict_types=1);
// POST /api/semesters/carry_forward_reservations.php — Carry a semester's schedule into another as "pending reach out" reservations: nothing is confirmed, generated or charged.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $source = $p['source_semester_id'] ?? (int)(SemesterManagement::previousSemester($p['target_semester_id'])['id'] ?? 0);
    if (!$source) {
        throw new NotFoundException('There is no earlier semester to carry forward from.');
    }
    return ['target_semester_id' => $p['target_semester_id'], 'source_semester_id' => $source]
        + ReservationManagement::carryForwardFromSemester($ctx, $p['target_semester_id'], $source);
});
