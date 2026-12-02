<?php
declare(strict_types=1);
// POST /api/users/send_account_invite.php — Send someone who cannot sign in yet the "set your password" email, giving them a login.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $user = ApiViews::needUser($p['id']);
    UserManagement::sendAccountInvite($ctx, $p['id']);
    return ['sent_to' => (string)$user['email'], 'what' => 'The "set your password" email.'];
});
