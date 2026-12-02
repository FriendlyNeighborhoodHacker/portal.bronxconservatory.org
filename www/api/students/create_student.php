<?php
declare(strict_types=1);
// POST /api/students/create_student.php — Add a student (a person with no login unless they have an email and are later invited).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::assertNotADuplicate($p);
    $instrumentIds = ApiViews::instrumentIds($p['instrument_ids'] ?? []);
    $person = StudentTeacherManagement::createStudent($ctx, Api::only($p, ['first_name', 'last_name', 'email', 'cell_phone', 'suffix', 'preferred_name',
        'date_of_birth', 'class_of', 'experience_level', 'school_name', 'grade']) + ['instrument_ids' => $instrumentIds]);
    // The rest of what was sent (address, emergency contact, ...): only what has a value, so adopting an account wipes nothing.
    $rest = array_filter(Api::only($p, array_diff(ApiViews::PERSON_FIELDS, ['first_name', 'last_name', 'email', 'cell_phone', 'suffix', 'preferred_name'])), fn($v) => $v !== null && $v !== '');
    if ($rest) {
        UserManagement::updateProfile($ctx, (int)$person['id'], $rest);
    }
    return ['existed' => $person['existed']] + ApiViews::studentDetail($ctx, (int)$person['id'], ApiViews::currentSemesterId() ?? 0);
});
