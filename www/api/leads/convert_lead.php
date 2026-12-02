<?php
declare(strict_types=1);
// POST /api/leads/convert_lead.php — Turn a lead into real people: the parent (an existing account with that email is used), each student with profile, instrument and family link, and...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $lead = ApiViews::need(LeadManagement::findLead($p['id']), 'Lead');
    if ((int)$lead['amount_paid_cents'] > 0) {
        Api::requireScope('billing:write', 'This family paid when registering, so converting them posts charges and moves their payment onto the ledgers.');
    }
    $options = ApiViews::leadConversionOptions($p['id'], $p['students'] ?? []);
    $result = LeadManagement::convertLeadReviewed($ctx, $p['id'], $options, $p['expected_payment_cents']);
    return [
        'parent_user_id' => $result['parent_user_id'], 'parent_existed' => $result['parent_existed'],
        // lead_student_id => the new student's user id
        'student_user_ids' => (object)$result['student_user_ids'],
        'reservation_ids' => $result['reservation_ids'], 'reservations_confirmed' => $result['reservations_confirmed'],
        'payment_recorded' => $result['payment_recorded'], 'parent_credit_cents' => $result['parent_credit_cents'], 'payment_notice' => $result['payment_notice'],
        'lead' => ApiSerialize::lead(LeadManagement::findLead($p['id'])),
        'next' => 'The parent has no login yet: send_lead_invite gives them one.',
    ];
});
