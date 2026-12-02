<?php
declare(strict_types=1);
// POST /api/users/send_password_reset.php — Send someone who can already sign in the "reset your password" email.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return ['sent_to' => UserManagement::sendPasswordResetByAdmin($ctx, $p['id']), 'what' => 'The "reset your password" email.'];
});
