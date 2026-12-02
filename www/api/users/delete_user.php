<?php
declare(strict_types=1);
// POST /api/users/delete_user.php — Delete a person: hidden, unable to sign in, history kept.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needUser($p['id']);
    UserManagement::deleteUser($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id']];
});
