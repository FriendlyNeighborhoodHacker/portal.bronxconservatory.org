<?php
declare(strict_types=1);
// GET /api/lessons/list_lesson_materials.php — The materials (links and files) on one lesson (lesson_id), or everything shared with a student in a semester (student_user_id).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if (isset($p['lesson_id'])) {
        LessonManagement::assertCanViewLesson($ctx, $p['lesson_id']);
        return ['materials' => ApiSerialize::list(ResourceManagement::resourcesForLesson($p['lesson_id']), [ApiSerialize::class, 'lessonMaterial'])];
    }
    if (!isset($p['student_user_id'])) {
        throw new ApiException('bad_request', 'Give lesson_id or student_user_id.');
    }
    ApiViews::needStudent($p['student_user_id']);
    UserManagement::assertCanView($ctx, $p['student_user_id']);
    return ['semester_id' => $p['semester_id'],
            'materials' => ApiSerialize::list(ResourceManagement::resourcesForStudentInSemester($p['student_user_id'], $p['semester_id']), [ApiSerialize::class, 'lessonMaterial'])];
});
