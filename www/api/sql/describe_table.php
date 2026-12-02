<?php
declare(strict_types=1);
// GET /api/sql/describe_table.php — One table: its columns (type, comment), keys, and what each foreign key points at.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['table' => ApiViews::need(SqlReadOnly::describeTable($p['table']), 'Table')];
});
