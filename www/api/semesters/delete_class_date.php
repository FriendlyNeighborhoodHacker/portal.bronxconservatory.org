<?php
declare(strict_types=1);
// POST /api/semesters/delete_class_date.php — Remove one class date from the calendar.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    SemesterManagement::deleteClassDate($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id']];
});
