<?php
declare(strict_types=1);
// GET /api/logs/list_emails_sent.php — The email log, newest first, without bodies: every email the portal tried to send and whether it went.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $filters = Api::only($p, ['to_email', 'success', 'since', 'until']);
    return ['emails' => ApiSerialize::list(EmailLog::list($filters, $p['limit'], $p['offset']), [ApiSerialize::class, 'emailSent']),
            'total' => EmailLog::count($filters)];
});
