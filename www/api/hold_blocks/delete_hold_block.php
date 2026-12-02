<?php
declare(strict_types=1);
// POST /api/hold_blocks/delete_hold_block.php — Remove one dated hold block ("no lunch this week").
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    HoldBlockManagement::deleteBlock($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id']];
});
