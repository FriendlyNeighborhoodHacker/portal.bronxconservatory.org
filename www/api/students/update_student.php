<?php
declare(strict_types=1);
// POST /api/students/update_student.php — Change a student's details.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['id']);
    // Admins, the student, and their parents (the rule UserManagement::updateProfile applies; the profile has no check of its own).
    UserManagement::assertCanView($ctx, $p['id']);
    $fields = Api::only($p, ApiViews::PERSON_FIELDS);
    if ($fields) {
        UserManagement::updateProfile($ctx, $p['id'], $fields);
    }
    $profile = array_filter(Api::only($p, ['date_of_birth', 'class_of', 'experience_level', 'school_name', 'grade']), fn($v) => $v !== null && $v !== '');
    if ($profile) {
        StudentTeacherManagement::ensureStudentProfile($ctx, $p['id'], array_map('strval', $profile));
    }
    if (array_key_exists('demographic', $p)) {
        StudentTeacherManagement::setStudentDemographic($ctx, $p['id'], $p['demographic']);
    }
    return ApiViews::studentDetail($ctx, $p['id'], ApiViews::currentSemesterId() ?? 0);
});
