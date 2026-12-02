<?php
declare(strict_types=1);
// GET /api/parents/search_parents.php — Find people who could be linked to a child as a parent, by name; existing parents first.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $rows = StudentTeacherManagement::searchPeopleForParentLink($p['q'], $p['for_child_user_id'] ?? null, $p['limit'] ?? 10);
    return ['matches' => ApiSerialize::list($rows, [ApiSerialize::class, 'person'])];
});
