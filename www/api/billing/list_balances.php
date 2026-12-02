<?php
declare(strict_types=1);
// GET /api/billing/list_balances.php — Where every student of a semester stands for that term: charged, paid, owed, whether past due and why, or when the next part is due.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $rows = [];
    foreach (Billing::balancesForSemester($p['semester_id']) as $row) {
        if (!empty($p['owing_only']) && $row['balance_cents'] <= 0) continue;
        if (!empty($p['past_due_only']) && !$row['behind']) continue;
        $rows[] = [
            'student_user_id' => $row['student_user_id'], 'name' => trim($row['first_name'] . ' ' . $row['last_name']), 'preferred_name' => $row['preferred_name'],
            'charged_cents' => $row['charged_cents'], 'paid_cents' => $row['paid_cents'], 'balance_cents' => $row['balance_cents'],
            'on_installment_plan' => $row['on_installment_plan'], 'past_due' => $row['behind'], 'past_due_reason' => $row['behind_reason'],
            'next_due' => $row['next_due'], 'total_balance_cents' => $row['total_balance_cents'],
        ];
    }
    return ['semester_id' => $p['semester_id'], 'students' => $rows,
            'totals' => ['charged_cents' => array_sum(array_column($rows, 'charged_cents')), 'paid_cents' => array_sum(array_column($rows, 'paid_cents')),
                         'balance_cents' => array_sum(array_column($rows, 'balance_cents'))]];
});
