<?php
declare(strict_types=1);
// GET /api/hold_blocks/list_hold_blocks.php — The dated hold blocks in a range of days.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if (!$ctx->admin) {
        // A teacher sees their own day; nobody else has hold blocks to see.
        if (isset($p['teacher_user_id']) && $p['teacher_user_id'] !== $ctx->id) {
            throw new ForbiddenException('You may see only your own hold blocks.');
        }
        $p['teacher_user_id'] = $ctx->id;
    }
    $blocks = isset($p['teacher_user_id'])
        ? HoldBlockManagement::holdBlocksBetweenForTeacher($p['teacher_user_id'], $p['from'], $p['to'])
        : HoldBlockManagement::holdBlocksBetween($p['from'], $p['to']);
    return ['from' => $p['from'], 'to' => $p['to'], 'hold_blocks' => ApiSerialize::list($blocks, [ApiSerialize::class, 'holdBlock'])];
});
