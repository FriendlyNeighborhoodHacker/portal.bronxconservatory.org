<?php
declare(strict_types=1);
// GET /api/teachers/list_teachers.php — Teachers, by name, with instruments.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['teachers' => ApiSerialize::list(StudentTeacherManagement::listTeachersFiltered($p['q'] ?? '', $p['instrument_id'] ?? null), [ApiSerialize::class, 'person'])];
});
