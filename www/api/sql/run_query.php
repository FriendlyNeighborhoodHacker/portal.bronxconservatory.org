<?php
declare(strict_types=1);
// POST /api/sql/run_query.php — Run one read-only SQL statement (SELECT, WITH, SHOW, DESCRIBE, EXPLAIN) and get the rows.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiLog::note('sql', $p['sql']);
    try {
        return SqlReadOnly::run($p['sql'], $p['limit'] ?? SqlReadOnly::DEFAULT_LIMIT);
    } catch (InvalidArgumentException $e) {
        throw new ApiException('query_refused', $e->getMessage());
    } catch (PDOException $e) {
        // The database's own refusal (a write on the read-only connection) or a mistake in the statement.
        throw new ApiException('query_refused', $e->getMessage());
    }
});
