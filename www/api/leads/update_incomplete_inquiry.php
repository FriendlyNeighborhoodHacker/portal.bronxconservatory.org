<?php
declare(strict_types=1);
// POST /api/leads/update_incomplete_inquiry.php — Correct the contact details or address on an uncompleted form, without finishing it.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $current = ApiViews::need(InquiryManagement::find($p['id']), 'Uncompleted form');
    [$contact, $address] = ApiViews::inquiryContactAndAddress($current, $p);
    InquiryManagement::saveContactAndAddress($ctx, $p['id'], $contact, $address);
    return ['incomplete_inquiry' => ApiSerialize::incompleteInquiry(InquiryManagement::find($p['id']))];
});
