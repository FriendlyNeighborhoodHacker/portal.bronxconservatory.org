<?php
declare(strict_types=1);
// GET /api/students/list_students.php — Students, by name.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $all = StudentTeacherManagement::listStudentsFiltered($p['q'] ?? '', $p['teacher_user_id'] ?? null, $p['instrument_id'] ?? null, $p['semester_id'] ?? null);
    return ['students' => ApiSerialize::list(array_slice($all, $p['offset'], $p['limit']), [ApiSerialize::class, 'person']), 'total' => count($all)];
});
