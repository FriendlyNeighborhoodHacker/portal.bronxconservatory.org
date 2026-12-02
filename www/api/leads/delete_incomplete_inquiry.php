<?php
declare(strict_types=1);
// POST /api/leads/delete_incomplete_inquiry.php — Delete an uncompleted form and its notes, for good.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::need(InquiryManagement::find($p['id']), 'Uncompleted form');
    InquiryManagement::delete($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id']];
});
