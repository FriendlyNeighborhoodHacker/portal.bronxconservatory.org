<?php
declare(strict_types=1);
// POST /api/billing/apply_parent_credit.php — Put a parent's credit toward one child's balance: as much as that child owes.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $applied = Billing::applyParentCreditByChoice($ctx, $p['parent_user_id'], $p['student_user_id']);
    return ['applied_cents' => $applied,
            'student_balance_cents' => Billing::balanceForStudentCents($p['student_user_id']),
            'parent_credit_cents' => Billing::parentCreditBalanceCents($p['parent_user_id'])];
});
