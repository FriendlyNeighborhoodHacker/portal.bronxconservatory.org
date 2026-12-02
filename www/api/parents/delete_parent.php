<?php
declare(strict_types=1);
// POST /api/parents/delete_parent.php — Delete a parent: hidden and unable to sign in, history kept, undone by restore_user.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needUser($p['id'], 'Parent');
    UserManagement::deleteUser($ctx, $p['id']);
    return ['deleted' => true, 'id' => $p['id']];
});
