<?php
declare(strict_types=1);
// GET /api/lessons/get_lesson.php — One lesson with its notes and materials.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    LessonManagement::assertCanViewLesson($ctx, $p['id']);
    return ApiViews::lessonDetail($p['id']);
});
