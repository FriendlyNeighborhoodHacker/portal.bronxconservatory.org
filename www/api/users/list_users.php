<?php
declare(strict_types=1);
// GET /api/users/list_users.php — Everyone with an account row, by name: q matches any word in a name or email.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $all = UserManagement::listUsers($p['q'] ?? '', !empty($p['include_deleted']));
    return ['users' => ApiSerialize::list(array_slice($all, $p['offset'], $p['limit']), [ApiSerialize::class, 'user']), 'total' => count($all)];
});
