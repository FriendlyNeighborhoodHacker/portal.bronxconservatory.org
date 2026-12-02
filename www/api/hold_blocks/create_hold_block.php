<?php
declare(strict_types=1);
// POST /api/hold_blocks/create_hold_block.php — Hold one slot on one date, with no weekly pattern behind it (a single afternoon out).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needTeacher($p['teacher_user_id']);
    ApiViews::need(LocationManagement::find($p['location_id']), 'Location');
    $id = HoldBlockManagement::createAdHocHoldBlock($ctx, [
        'semester_id' => $p['semester_id'], 'teacher_user_id' => $p['teacher_user_id'], 'location_id' => $p['location_id'],
        'start_datetime' => $p['date'] . ' ' . $p['start_time'] . ':00', 'duration_minutes' => $p['duration_minutes'],
        'title' => $p['title'], 'block_type' => ($p['block_type'] ?? '') !== '' ? $p['block_type'] : 'hold',
    ]);
    return ['hold_block' => ApiSerialize::holdBlock(HoldBlockManagement::getBlock($id))];
});
