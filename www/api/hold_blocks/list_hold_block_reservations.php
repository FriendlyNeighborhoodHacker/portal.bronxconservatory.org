<?php
declare(strict_types=1);
// GET /api/hold_blocks/list_hold_block_reservations.php — A semester's standing hold blocks: a teacher's non-lesson time every week (lunch, an errand), or a group class taught in the slot (block_type guita...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['semester_id' => $p['semester_id'],
            'hold_block_reservations' => ApiSerialize::list(HoldBlockManagement::holdBlockReservationsForSemester($p['semester_id']), [ApiSerialize::class, 'holdBlockReservation'])];
});
