<?php
declare(strict_types=1);
// GET /api/users/get_user.php — One person by id or by email, with their roles.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    if (isset($p['id'])) {
        $user = UserManagement::findById($p['id']);
    } elseif (($p['email'] ?? '') !== '') {
        $user = UserManagement::findByEmailAnyState($p['email']);
    } else {
        throw new ApiException('bad_request', 'Give id or email.');
    }
    // Someone who may not look gets the same answer whether or not the person exists.
    if (!$user || (!$ctx->admin && !empty($user['is_deleted']))) {
        if (!$ctx->admin) {
            throw new ForbiddenException('You may not see that person.');
        }
        throw new NotFoundException('User not found.');
    }
    UserManagement::assertCanView($ctx, (int)$user['id']);
    return ['user' => ApiSerialize::user($user), 'roles' => Application::rolesForUser((int)$user['id']),
            'instruments' => ['plays' => InstrumentCatalog::namesForStudent((int)$user['id']), 'teaches' => InstrumentCatalog::namesForTeacher((int)$user['id'])]];
});
