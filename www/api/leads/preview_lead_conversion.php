<?php
declare(strict_types=1);
// GET /api/leads/preview_lead_conversion.php — What converting a lead would do, without doing it: whose account the parent becomes, which students are created, which slots are booked and whether...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::need(LeadManagement::findLead($p['id']), 'Lead');
    $review = LeadManagement::conversionReview($p['id'], ApiViews::leadConversionOptions($p['id'], $p['students'] ?? []));
    return ['review' => $review + ['expected_payment_cents' => (int)$review['payment_cents']]];
});
