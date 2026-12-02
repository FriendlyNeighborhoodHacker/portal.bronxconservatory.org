<?php
declare(strict_types=1);
// POST /api/hold_blocks/delete_hold_block_reservation.php — Delete a standing hold block and its future dated blocks.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::need(HoldBlockManagement::findHoldBlockReservation($p['id']), 'Hold block');
    HoldBlockManagement::deleteHoldBlockReservation($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id']];
});
