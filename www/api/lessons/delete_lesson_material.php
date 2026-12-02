<?php
declare(strict_types=1);
// POST /api/lessons/delete_lesson_material.php — Remove a material from a lesson.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ResourceManagement::deleteResource($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id']];
});
