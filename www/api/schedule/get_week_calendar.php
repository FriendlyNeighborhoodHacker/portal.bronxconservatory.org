<?php
declare(strict_types=1);
// GET /api/schedule/get_week_calendar.php — The real lessons and hold blocks of one week (Sunday to Saturday, the week containing date), under the teacher and location where each actually hap...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $ts = strtotime($p['date'] ?? date('Y-m-d'));
    $from = date('Y-m-d', strtotime('-' . (int)date('w', $ts) . ' days', $ts));
    $to = date('Y-m-d', strtotime('+6 days', strtotime($from)));
    $lessons = array_filter(LessonManagement::lessonsBetween($from, $to, null, !empty($p['include_cancelled'])), fn(array $l): bool =>
        (!isset($p['teacher_user_id']) || $p['teacher_user_id'] === (int)$l['effective_teacher_user_id'])
        && (!isset($p['location_id']) || $p['location_id'] === (int)$l['effective_location_id']));
    $holds = array_filter(HoldBlockManagement::holdBlocksBetween($from, $to), fn(array $b): bool =>
        (!isset($p['teacher_user_id']) || $p['teacher_user_id'] === (int)$b['teacher_user_id'])
        && (!isset($p['location_id']) || $p['location_id'] === (int)$b['location_id']));
    return ['from' => $from, 'to' => $to,
            'lessons' => ApiSerialize::list($lessons, [ApiSerialize::class, 'lesson']),
            'hold_blocks' => ApiSerialize::list($holds, [ApiSerialize::class, 'holdBlock'])];
});
