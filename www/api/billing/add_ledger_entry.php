<?php
declare(strict_types=1);
// POST /api/billing/add_ledger_entry.php — Add a custom line to a student's ledger: a debit (a charge) or a credit (an adjustment in their favour), explained by description.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['student_user_id']);
    $entryId = Billing::addCustomEntry($ctx, $p['student_user_id'], $p['accounting_type'], $p['amount_cents'], ApiViews::optionalSemesterId($p), $p['description']);
    return ['entry' => ApiViews::ledgerEntry($p['student_user_id'], $entryId), 'student_balance_cents' => Billing::balanceForStudentCents($p['student_user_id'])];
});
