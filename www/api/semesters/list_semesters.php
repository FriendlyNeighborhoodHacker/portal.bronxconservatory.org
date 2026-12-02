<?php
declare(strict_types=1);
// GET /api/semesters/list_semesters.php — Every semester, newest first; is_current marks the one the portal treats as current (the one containing today, else the next, else the latest).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $current = ApiViews::currentSemesterId();
    return ['semesters' => array_map(fn(array $s) => ApiSerialize::semester($s, $ctx->admin, $current), SemesterManagement::listSemesters())];
});
