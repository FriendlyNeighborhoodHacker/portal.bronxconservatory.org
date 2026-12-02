<?php
declare(strict_types=1);
// GET /api/lessons/list_lesson_notes.php — The notes on one lesson (lesson_id), or every lesson note for a student, newest lesson first (student_user_id, optionally one semester).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if (isset($p['lesson_id'])) {
        LessonManagement::assertCanViewLesson($ctx, $p['lesson_id']);
        return ['notes' => ApiSerialize::list(NotesManagement::lessonNotesForLesson($p['lesson_id']), [ApiSerialize::class, 'lessonNote'])];
    }
    if (!isset($p['student_user_id'])) {
        throw new ApiException('bad_request', 'Give lesson_id or student_user_id.');
    }
    ApiViews::needStudent($p['student_user_id']);
    // Every note across a student's lessons is the family's and the office's view; a teacher reads them lesson by lesson.
    UserManagement::assertCanView($ctx, $p['student_user_id']);
    return ['notes' => ApiSerialize::list(NotesManagement::allLessonNotesForStudent($p['student_user_id'], $p['semester_id'] ?? null), [ApiSerialize::class, 'lessonNote'])];
});
