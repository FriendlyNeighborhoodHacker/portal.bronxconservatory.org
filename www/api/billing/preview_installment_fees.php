<?php
declare(strict_types=1);
// GET /api/billing/preview_installment_fees.php — Who the installment-fee sweep would charge if it ran now: confirmed students of a semester in progress who still owe part of it and do not carry th...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $preview = Billing::applyAutomaticInstallmentFees($ctx, null, true);
    $total = array_sum(array_column($preview['applied'], 'amount_cents'));
    return ['would_charge' => $preview['applied'], 'students_skipped' => $preview['skipped'], 'semesters_in_progress' => $preview['semesters'],
            'total_cents' => $total, 'expected_total_cents' => $total];
});
