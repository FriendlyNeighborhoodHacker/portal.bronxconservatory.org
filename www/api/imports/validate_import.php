<?php
declare(strict_types=1);
// POST /api/imports/validate_import.php — Check a CSV for one import and say what each row would do, without writing anything.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $result = ImportFlows::validate($p['type'], $p['csv'], $p['semester_id'] ?? null, $p['mapping'] ?? [], ($p['delimiter'] ?? '') === 'tab' ? "\t" : ',');
    // What each row would do. Keys beginning "_" are the importer's own working notes.
    $rows = array_map(fn(array $row) => [
        'row' => $row['row'] ?? null, 'status' => $row['status'], 'will' => $row['changes'] ?? '', 'messages' => $row['messages'] ?? [],
        'data' => array_filter($row['data'] ?? [], fn($key) => !str_starts_with((string)$key, '_'), ARRAY_FILTER_USE_KEY),
    ], $result['rows']);
    $valid = count(array_filter($rows, fn(array $row): bool => $row['status'] === 'valid'));

    return ['type' => $p['type'], 'columns' => array_combine($result['headers'], $result['mapping']) ?: new stdClass(),
            'valid' => $valid, 'errors' => count($rows) - $valid, 'rows' => $rows];
});
