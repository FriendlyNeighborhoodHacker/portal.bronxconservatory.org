<?php
declare(strict_types=1);
// GET /api/teachers/search_teachers.php — A quick name lookup: teachers whose name starts with the words typed.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $rows = StudentTeacherManagement::searchTeachersByNamePrefix($p['q'], $p['limit'] ?? 10);
    return ['matches' => array_map(fn(array $r) => ['id' => (int)$r['id'], 'label' => ApiViews::label($r)], $rows)];
});
