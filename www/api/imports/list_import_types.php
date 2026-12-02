<?php
declare(strict_types=1);
// GET /api/imports/list_import_types.php — The CSV imports the portal has (locations, teachers, people, class days, class dates, teacher assignments, hold blocks, the schedule, opening charg...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $out = [];
    foreach (ImportFlows::all() as $type => $flow) {
        $class = $flow['class'];
        $out[] = ['type' => $type, 'title' => $flow['title'], 'needs_semester' => $flow['needs_semester'], 'columns' => $class::targetFields()];
    }
    return ['import_types' => $out];
});
