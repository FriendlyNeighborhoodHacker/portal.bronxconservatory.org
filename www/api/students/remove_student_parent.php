<?php
declare(strict_types=1);
// POST /api/students/remove_student_parent.php — Unlink a parent from a student.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if (!StudentTeacherManagement::isParentOf($p['parent_user_id'], $p['student_user_id'])) {
        throw new NotFoundException('That person is not linked to that student as a parent.');
    }
    StudentTeacherManagement::unlinkParentChild($ctx, $p['parent_user_id'], $p['student_user_id']);
    return ['parents' => ApiSerialize::list(StudentTeacherManagement::parentsOfStudent($p['student_user_id']), [ApiSerialize::class, 'person'])];
});
