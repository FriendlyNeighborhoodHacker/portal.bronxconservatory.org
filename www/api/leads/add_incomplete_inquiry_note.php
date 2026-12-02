<?php
declare(strict_types=1);
// POST /api/leads/add_incomplete_inquiry_note.php — Add a staff note to an uncompleted form.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $noteId = InquiryManagement::addNote($ctx, $p['id'], $p['body']);
    return ['note_id' => $noteId, 'notes' => ApiSerialize::list(InquiryManagement::notesFor($p['id']), [ApiSerialize::class, 'staffNote'])];
});
