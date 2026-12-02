<?php
declare(strict_types=1);
// GET /api/semesters/get_semester.php — One semester with its active locations and each location's class days and hours.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['semester' => ApiViews::semesterDetail(SemesterManagement::find($p['id']), $ctx->admin)];
});
