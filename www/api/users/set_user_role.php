<?php
declare(strict_types=1);
// POST /api/users/set_user_role.php — Make someone an admin or a developer, or take that away (value 1/0).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    UserManagement::setRoleFlag($ctx, $p['id'], $p['role'], (bool)$p['value']);
    Application::clearRolesCacheForTesting();   // roles are cached per request; this one just changed them
    $user = UserManagement::findById($p['id']);
    return ['user' => ApiSerialize::user($user), 'roles' => Application::rolesForUser($p['id'])];
});
