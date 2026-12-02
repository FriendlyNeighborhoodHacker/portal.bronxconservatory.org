<?php
declare(strict_types=1);
// GET /api/billing/get_student_ledger.php — A student's account: every ledger line (a debit is a charge; a credit is a payment, scholarship or adjustment), the balance, and where each term st...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needUser($p['student_user_id'], 'Student');
    Billing::assertCanViewStudentLedger($ctx, $p['student_user_id']);
    return [
        'student_user_id' => $p['student_user_id'],
        'entries' => ApiSerialize::list(Billing::ledgerForStudent($p['student_user_id'], ApiViews::optionalSemesterId($p)), [ApiSerialize::class, 'ledgerEntry']),
        // positive balance_cents = the family owes; negative = they are in credit
        'balance' => ApiViews::balanceSummary($p['student_user_id']),
        'parent_credit_available_cents' => Billing::parentCreditAvailableForStudent($p['student_user_id']),
    ];
});
