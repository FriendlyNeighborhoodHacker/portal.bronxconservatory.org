<?php
declare(strict_types=1);
// POST /api/hold_blocks/update_hold_block.php — Change one dated hold block only: its time that day, its length, or its title (empty title: back to the standing one).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::need(HoldBlockManagement::getBlock($p['id']), 'Hold block');
    if (!array_key_exists('start_time', $p) && !array_key_exists('duration_minutes', $p) && !array_key_exists('title', $p)) {
        throw new ApiException('bad_request', 'Nothing to change was sent.');
    }
    if (($p['start_time'] ?? null) !== null) {
        HoldBlockManagement::rescheduleBlockWithinDay($ctx, $p['id'], $p['start_time']);
    }
    if (($p['duration_minutes'] ?? null) !== null) {
        HoldBlockManagement::setBlockDuration($ctx, $p['id'], $p['duration_minutes']);
    }
    if (array_key_exists('title', $p)) {
        HoldBlockManagement::setBlockTitleOverride($ctx, $p['id'], $p['title'] !== '' ? $p['title'] : null);
    }
    return ['hold_block' => ApiSerialize::holdBlock(HoldBlockManagement::getBlock($p['id']))];
});
