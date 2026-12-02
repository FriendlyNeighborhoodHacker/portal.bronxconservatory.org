<?php
declare(strict_types=1);
// POST /api/teachers/create_teacher.php — Add a teacher.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::assertNotADuplicate($p);
    $instrumentIds = ApiViews::instrumentIds($p['instrument_ids'] ?? []);
    $person = StudentTeacherManagement::createTeacher($ctx, Api::only($p, ['first_name', 'last_name', 'email', 'cell_phone', 'suffix', 'preferred_name', 'bio', 'gender'])
        + ['instrument_ids' => $instrumentIds]);
    $rest = array_filter(Api::only($p, array_diff(ApiViews::PERSON_FIELDS, ['first_name', 'last_name', 'email', 'cell_phone', 'suffix', 'preferred_name'])), fn($v) => $v !== null && $v !== '');
    if ($rest) {
        UserManagement::updateProfile($ctx, (int)$person['id'], $rest);
    }
    [$user, $profile] = ApiViews::needTeacher((int)$person['id']);
    return ['existed' => $person['existed'],
            'teacher' => ApiSerialize::user($user) + ['instruments' => InstrumentCatalog::namesForTeacher((int)$person['id']), 'profile' => ApiSerialize::teacherProfile($profile)]];
});
