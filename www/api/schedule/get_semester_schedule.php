<?php
declare(strict_types=1);
// GET /api/schedule/get_semester_schedule.php — The standing weekly schedule of a semester: for each class day, each (location, teacher) column with its reservations (student, time, length, statu...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $grid = ScheduleGridData::semesterWeeklyGrid($p['semester_id']);
    $clock = fn(int $minutes): string => sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    $days = [];
    foreach ($grid['bands'] as $band) {
        if (isset($p['day_of_week']) && $p['day_of_week'] !== (int)$band['day']) continue;
        $columns = [];
        foreach ($band['columns'] as $column) {
            if (isset($p['teacher_user_id']) && $p['teacher_user_id'] !== (int)$column['teacher_user_id']) continue;
            if (isset($p['location_id']) && $p['location_id'] !== (int)$column['location_id']) continue;
            $cells = [];
            foreach ($grid['occupants'] as $occupant) {
                if ((int)$occupant['day_of_week'] !== (int)$band['day'] || (int)$occupant['location_id'] !== (int)$column['location_id']
                    || (int)$occupant['teacher_user_id'] !== (int)$column['teacher_user_id']) continue;
                if ($occupant['kind'] === 'hold') {
                    $cells[] = ['kind' => 'hold_block'] + ApiSerialize::holdBlockReservation($occupant);
                    continue;
                }
                $balance = $grid['balances'][(int)$occupant['student_user_id']] ?? null;
                $cells[] = ['kind' => 'reservation'] + ApiSerialize::reservation($occupant) + [
                    'semester_charged_cents' => $balance['semester_debit_cents'] ?? 0,
                    'semester_credited_cents' => $balance['semester_credit_cents'] ?? 0,
                    'student_total_balance_cents' => $balance['total_balance_cents'] ?? 0,
                ];
            }
            usort($cells, fn(array $a, array $b): int => strcmp((string)$a['start_time'], (string)$b['start_time']));
            $columns[] = ApiSerialize::locationTeacher($column) + ['not_assigned_this_day' => !empty($column['is_extra']), 'occupants' => $cells];
        }
        $days[] = ['day_of_week' => (int)$band['day'], 'day_name' => ApiSerialize::dayName((int)$band['day']),
                   'first_slot' => $clock($band['bounds'][0]), 'last_slot' => $clock($band['bounds'][1]), 'columns' => $columns];
    }
    return ['semester_id' => $p['semester_id'], 'slot_minutes' => ScheduleGridData::SLOT_MINUTES, 'days' => $days];
});
