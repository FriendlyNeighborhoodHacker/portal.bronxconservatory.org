<?php
declare(strict_types=1);
// POST /api/hold_blocks/update_hold_block_reservation.php — Move, resize, retitle or retype a standing hold block.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::need(HoldBlockManagement::findHoldBlockReservation($p['id']), 'Hold block');
    $fields = array_filter(Api::only($p, ['teacher_user_id', 'location_id', 'day_of_week', 'start_time', 'duration_minutes', 'title', 'block_type']), fn($v) => $v !== null && $v !== '');
    if (!$fields) {
        throw new ApiException('bad_request', 'Nothing to change was sent.');
    }
    HoldBlockManagement::updateHoldBlockReservation($ctx, $p['id'], $fields);
    return ['hold_block_reservation' => ApiSerialize::holdBlockReservation(HoldBlockManagement::findHoldBlockReservation($p['id']))];
});
