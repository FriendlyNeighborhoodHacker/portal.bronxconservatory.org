<?php
declare(strict_types=1);
// POST /api/lessons/add_lesson_note.php — Add a note to a lesson's thread, signed with this account.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['note' => ApiSerialize::lessonNote(NotesManagement::addLessonNote($ctx, $p['lesson_id'], $p['body']))];
});
