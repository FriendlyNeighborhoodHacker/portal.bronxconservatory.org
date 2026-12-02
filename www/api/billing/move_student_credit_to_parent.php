<?php
declare(strict_types=1);
// POST /api/billing/move_student_credit_to_parent.php — Move some of a student's credit up to a parent's credit, so a sibling's charges can use it.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needStudent($p['student_user_id']);
    Billing::moveStudentCreditToParent($ctx, $p['student_user_id'], $p['parent_user_id'], $p['amount_cents'], $p['note'] ?? '');
    return ['moved_cents' => $p['amount_cents'],
            'student_balance_cents' => Billing::balanceForStudentCents($p['student_user_id']),
            'parent_credit_cents' => Billing::parentCreditBalanceCents($p['parent_user_id'])];
});
