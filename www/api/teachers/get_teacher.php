<?php
declare(strict_types=1);
// GET /api/teachers/get_teacher.php — One teacher: details, instruments, where and when they teach in the semester, and their students.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    [$user, $profile] = ApiViews::needTeacher($p['id']);
    if (!$ctx->admin && $ctx->id !== $p['id']) {
        throw new ForbiddenException('A teacher\'s page is for admins and that teacher.');
    }
    return [
        'teacher' => ApiSerialize::user($user) + ['instruments' => InstrumentCatalog::namesForTeacher($p['id']), 'profile' => ApiSerialize::teacherProfile($profile)],
        'semester_id' => $p['semester_id'],
        'teaches_at' => ApiSerialize::list(SemesterManagement::locationTeacherDaysForTeacher($p['semester_id'], $p['id']), [ApiSerialize::class, 'locationTeacher']),
        'students' => array_map(fn(array $s) => ['id' => (int)$s['id'], 'name' => ApiSerialize::name($s), 'preferred_name' => $s['preferred_name'], 'reservation_status' => $s['reservation_status']],
            StudentTeacherManagement::studentsForTeacherInSemester($p['id'], $p['semester_id'])),
    ];
});
