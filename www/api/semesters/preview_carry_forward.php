<?php
declare(strict_types=1);
// GET /api/semesters/preview_carry_forward.php — What carrying last semester's schedule into a new semester would do, row by row: who would be reserved, and who cannot be (their teacher no longer...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $source = $p['source_semester_id'] ?? (int)(SemesterManagement::previousSemester($p['target_semester_id'])['id'] ?? 0);
    if (!$source) {
        throw new NotFoundException('There is no earlier semester to carry forward from.');
    }
    $rows = array_map(fn(array $row) => ['row' => $row['row'], 'status' => $row['status'], 'will' => $row['changes'], 'messages' => $row['messages']] + $row['data'],
        ReservationManagement::carryForwardPreview($p['target_semester_id'], $source));
    return ['target_semester_id' => $p['target_semester_id'], 'source_semester_id' => $source, 'rows' => $rows];
});
