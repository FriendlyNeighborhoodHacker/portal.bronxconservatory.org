<?php
declare(strict_types=1);
// POST /api/reservations/create_reservation.php — Reserve a weekly slot for a student for a semester.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['student_user_id']);
    ApiViews::needTeacher($p['teacher_user_id']);
    // Always pending here: confirming posts charges, and that is set_reservation_status's job, after a preview.
    $id = ReservationManagement::createReservation($ctx, [
        'semester_id' => $p['semester_id'],
        'teacher_user_id' => $p['teacher_user_id'],
        'location_id' => $p['location_id'],
        'student_user_id' => $p['student_user_id'],
        'day_of_week' => $p['day_of_week'],
        'start_time' => $p['start_time'],
        'duration_minutes' => $p['duration_minutes'] ?? 30,
        'status' => ($p['status'] ?? '') !== '' ? $p['status'] : 'pending_reach_out',
        'first_lesson_date' => $p['first_lesson_date'] ?? null,
    ]);
    return ['reservation' => ApiSerialize::reservation(ReservationManagement::findReservation($id))];
});
