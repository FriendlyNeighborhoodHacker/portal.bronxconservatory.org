<?php
declare(strict_types=1);
// GET /api/leads/get_incomplete_inquiry.php — One uncompleted form with its staff notes.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['incomplete_inquiry' => ApiSerialize::incompleteInquiry(ApiViews::need(InquiryManagement::find($p['id']), 'Uncompleted form')),
            'notes' => ApiSerialize::list(InquiryManagement::notesFor($p['id']), [ApiSerialize::class, 'staffNote'])];
});
