<?php
declare(strict_types=1);
// POST /api/students/add_student_parent.php — Link a parent to a student: an existing person (parent_user_id; find them with search_parents), or a new one given by name and optionally email and...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['student_user_id']);
    if (isset($p['parent_user_id'])) {
        ApiViews::needUser($p['parent_user_id'], 'Parent');
        $parentId = $p['parent_user_id'];
        $existed = true;
    } else {
        if (($p['first_name'] ?? '') === '' || ($p['last_name'] ?? '') === '') {
            throw new ApiException('bad_request', 'Give parent_user_id, or the parent\'s first_name and last_name.');
        }
        $person = UserManagement::adoptOrCreatePerson($ctx, Api::only($p, ['first_name', 'last_name', 'email', 'cell_phone']));
        $parentId = (int)$person['id'];
        $existed = (bool)$person['existed'];
    }
    if ($parentId === $p['student_user_id']) {
        throw new InvalidArgumentException('A person cannot be their own parent.');
    }
    StudentTeacherManagement::linkParentChild($ctx, $parentId, $p['student_user_id'], ($p['role'] ?? '') !== '' ? $p['role'] : null);
    return ['parent_user_id' => $parentId, 'existed' => $existed,
            'parents' => ApiSerialize::list(StudentTeacherManagement::parentsOfStudent($p['student_user_id']), [ApiSerialize::class, 'person'])];
});
