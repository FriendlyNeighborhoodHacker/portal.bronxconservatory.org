<?php
declare(strict_types=1);
// GET /api/reservations/get_reservation.php — One reservation with the lessons it generated and how many are used and remaining.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $reservation = ApiViews::need(ReservationManagement::findReservation($p['id']), 'Reservation');
    $lessons = array_filter(
        LessonManagement::lessonsForStudentsInSemesters([(int)$reservation['student_user_id']], [(int)$reservation['semester_id']]),
        fn(array $l): bool => (int)($l['semester_lesson_reservation_id'] ?? 0) === $p['id']
    );
    return ['reservation' => ApiSerialize::reservation($reservation),
            'lesson_counts' => Billing::lessonsUsedAndRemaining($p['id'], (int)$reservation['semester_id']),
            'lessons' => ApiSerialize::list($lessons, [ApiSerialize::class, 'lesson'])];
});
