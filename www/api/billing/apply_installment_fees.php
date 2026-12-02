<?php
declare(strict_types=1);
// POST /api/billing/apply_installment_fees.php — Run the installment-fee sweep now.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $result = Billing::applyInstallmentFeesReviewed($ctx, $p['expected_total_cents']);
    return ['charged' => $result['applied'], 'students_skipped' => $result['skipped'], 'total_cents' => array_sum(array_column($result['applied'], 'amount_cents'))];
});
