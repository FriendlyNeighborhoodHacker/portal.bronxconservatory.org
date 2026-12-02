<?php
declare(strict_types=1);
// POST /api/imports/commit_import.php — Validate a CSV again and import its valid rows; rows with errors are skipped, as on the site.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if ($p['type'] === 'ledger_entries') {
        Api::requireScope('billing:write', 'This import posts charges and payments to ledgers.');
    }

    $result = ImportFlows::validate($p['type'], $p['csv'], $p['semester_id'] ?? null, $p['mapping'] ?? [], ($p['delimiter'] ?? '') === 'tab' ? "\t" : ',');
    // What each row would do. Keys beginning "_" are the importer's own working notes.
    $rows = array_map(fn(array $row) => [
        'row' => $row['row'] ?? null, 'status' => $row['status'], 'will' => $row['changes'] ?? '', 'messages' => $row['messages'] ?? [],
        'data' => array_filter($row['data'] ?? [], fn($key) => !str_starts_with((string)$key, '_'), ARRAY_FILTER_USE_KEY),
    ], $result['rows']);
    $valid = count(array_filter($rows, fn(array $row): bool => $row['status'] === 'valid'));

    $class = $result['class'];
    $summary = $class::commit($ctx, $result['rows'], $result['context']);
    return ['type' => $p['type'], 'created' => (int)($summary['created'] ?? 0), 'updated' => (int)($summary['updated'] ?? 0), 'skipped' => (int)($summary['skipped'] ?? 0),
            'rows_with_errors' => array_values(array_filter($rows, fn(array $row): bool => $row['status'] !== 'valid'))];
});
