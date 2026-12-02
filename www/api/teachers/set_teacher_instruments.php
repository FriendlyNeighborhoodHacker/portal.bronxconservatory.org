<?php
declare(strict_types=1);
// POST /api/teachers/set_teacher_instruments.php — Replace the list of instruments a teacher teaches.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needTeacher($p['id']);
    InstrumentCatalog::setTeacherInstruments($ctx, $p['id'], ApiViews::instrumentIds($p['instrument_ids']));
    return ['id' => $p['id'], 'instruments' => InstrumentCatalog::namesForTeacher($p['id'])];
});
