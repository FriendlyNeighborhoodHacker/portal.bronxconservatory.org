<?php
declare(strict_types=1);
// GET /api/sql/describe_tables.php — Every database table with what it holds and roughly how many rows.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['tables' => SqlReadOnly::describeTables()];
});
