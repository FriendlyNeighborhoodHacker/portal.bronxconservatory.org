<?php
declare(strict_types=1);
// GET /api/schedule/check_slot.php — Is one weekly slot free for a teacher? Answers free true/false with the reason, checking the teacher's whole week at every location.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if ($p['day_of_week'] < 0 || $p['day_of_week'] > 6) {
        throw new ApiException('bad_request', 'day_of_week is 0 (Sunday) through 6 (Saturday).');
    }
    if ($p['duration_minutes'] <= 0 || $p['duration_minutes'] > 240) {
        throw new ApiException('bad_request', 'duration_minutes must be between 1 and 240.');
    }
    if (!SemesterManagement::isTeacherAtLocation($p['semester_id'], $p['location_id'], $p['teacher_user_id'], $p['day_of_week'])) {
        return ['free' => false, 'reason' => 'That teacher is not assigned to that location on that day this semester.'];
    }
    $conflict = ScheduleConflicts::weeklySlotConflict(
        $p['semester_id'], $p['teacher_user_id'], $p['day_of_week'], $p['start_time'] . ':00', $p['duration_minutes'],
        isset($p['ignore_reservation_id']) ? ['reservation_id' => $p['ignore_reservation_id']] : []
    );
    return ['free' => $conflict === null, 'reason' => $conflict];
});
