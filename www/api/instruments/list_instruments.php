<?php
declare(strict_types=1);
// GET /api/instruments/list_instruments.php — The fixed list of instruments, with the ids other tools take.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['instruments' => array_map(fn(array $i) => ['id' => (int)$i['id'], 'name' => (string)$i['name']], InstrumentCatalog::all())];
});
