<?php
declare(strict_types=1);
// GET /api/reservations/list_reservations.php — Standing weekly reservations of a semester, optionally one student's, one teacher's, or one status.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if (isset($p['student_user_id'])) {
        $rows = ReservationManagement::reservationsForStudent($p['student_user_id'], $p['semester_id']);
    } elseif (isset($p['teacher_user_id'])) {
        $rows = ReservationManagement::reservationsForTeacher($p['teacher_user_id'], $p['semester_id']);
    } else {
        $rows = ReservationManagement::reservationsForSemester($p['semester_id']);
    }
    $rows = array_filter($rows, fn(array $r): bool =>
        (!isset($p['teacher_user_id']) || $p['teacher_user_id'] === (int)$r['teacher_user_id'])
        && (($p['status'] ?? '') === '' || $p['status'] === $r['status']));
    return ['semester_id' => $p['semester_id'], 'reservations' => ApiSerialize::list($rows, [ApiSerialize::class, 'reservation'])];
});
