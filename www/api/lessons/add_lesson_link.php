<?php
declare(strict_types=1);
// POST /api/lessons/add_lesson_link.php — Attach a link (a practice video, a sheet music page) to a lesson.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $id = ResourceManagement::addLinkResource($ctx, $p['lesson_id'], $p['title'] ?? '', $p['url']);
    return ['material' => ApiSerialize::lessonMaterial(ResourceManagement::find($id))];
});
