<?php
declare(strict_types=1);
// POST /api/lessons/upload_lesson_file.php — Attach a file to a lesson (multipart form, field "file"): PDF, image, audio or video, 50 MB at most.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new ApiException('bad_request', 'Send the file as multipart form data, in a field named "file".');
    }
    $id = ResourceManagement::addFileResource($ctx, $p['lesson_id'], $p['title'] ?? '', $file);
    return ['material' => ApiSerialize::lessonMaterial(ResourceManagement::find($id))];
});
