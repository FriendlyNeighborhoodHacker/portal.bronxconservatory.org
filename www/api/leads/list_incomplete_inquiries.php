<?php
declare(strict_types=1);
// GET /api/leads/list_incomplete_inquiries.php — Public forms a family started and never finished, newest first: a call list.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['incomplete_inquiries' => ApiSerialize::list(InquiryManagement::listIncomplete(min(200, $p['limit']), $p['offset']), [ApiSerialize::class, 'incompleteInquiry']),
            'total' => InquiryManagement::countIncomplete()];
});
