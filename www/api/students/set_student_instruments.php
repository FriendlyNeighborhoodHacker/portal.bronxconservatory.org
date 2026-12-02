<?php
declare(strict_types=1);
// POST /api/students/set_student_instruments.php — Replace the list of instruments a student plays.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['id']);
    InstrumentCatalog::setStudentInstruments($ctx, $p['id'], ApiViews::instrumentIds($p['instrument_ids']));
    return ['id' => $p['id'], 'instruments' => InstrumentCatalog::namesForStudent($p['id'])];
});
