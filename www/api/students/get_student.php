<?php
declare(strict_types=1);
// GET /api/students/get_student.php — One student: details, parents, instruments, their reservations in the semester, balance and make-up credits.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ApiViews::studentDetail($ctx, $p['id'], $p['semester_id']);
});
