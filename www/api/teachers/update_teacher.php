<?php
declare(strict_types=1);
// POST /api/teachers/update_teacher.php — Change a teacher's details, bio or gender.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needTeacher($p['id']);
    $fields = Api::only($p, ApiViews::PERSON_FIELDS);
    if ($fields) {
        UserManagement::updateProfile($ctx, $p['id'], $fields);
    }
    $profileFields = array_filter(Api::only($p, ['bio', 'gender']), fn($v) => $v !== null && $v !== '');
    if ($profileFields) {
        StudentTeacherManagement::ensureTeacherProfile($ctx, $p['id'], $profileFields);
    }
    [$user, $profile] = ApiViews::needTeacher($p['id']);
    return ['teacher' => ApiSerialize::user($user) + ['instruments' => InstrumentCatalog::namesForTeacher($p['id']), 'profile' => ApiSerialize::teacherProfile($profile)]];
});
