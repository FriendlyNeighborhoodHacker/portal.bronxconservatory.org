<?php
declare(strict_types=1);
// POST /api/billing/record_payment.php — Record a payment received outside the portal (check, cash, Zelle) as a credit on a student's ledger.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['student_user_id']);
    $entryId = Billing::recordManualPayment($ctx, $p['student_user_id'], $p['amount_cents'], $p['date'] ?? date('Y-m-d'), ApiViews::optionalSemesterId($p), $p['description']);
    return ['entry' => ApiViews::ledgerEntry($p['student_user_id'], $entryId), 'student_balance_cents' => Billing::balanceForStudentCents($p['student_user_id'])];
});
