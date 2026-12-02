<?php
declare(strict_types=1);
// POST /api/billing/apply_scholarship.php — Apply a scholarship: a credit on a student's ledger, dated today.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['student_user_id']);
    $entryId = Billing::applyScholarship($ctx, $p['student_user_id'], ApiViews::optionalSemesterId($p), $p['amount_cents'], $p['description']);
    return ['entry' => ApiViews::ledgerEntry($p['student_user_id'], $entryId), 'student_balance_cents' => Billing::balanceForStudentCents($p['student_user_id'])];
});
