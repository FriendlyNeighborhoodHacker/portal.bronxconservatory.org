<?php
declare(strict_types=1);
// POST /api/users/restore_user.php — Bring back a deleted person.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::need(UserManagement::findById($p['id']), 'User');
    UserManagement::restoreUser($ctx, $p['id']);
    return ['user' => ApiSerialize::user(UserManagement::findById($p['id']))];
});
