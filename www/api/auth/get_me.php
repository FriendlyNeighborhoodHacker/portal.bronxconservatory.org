<?php
declare(strict_types=1);
// GET /api/auth/get_me.php — Who this token acts as: the person, their roles (admin, teacher, parent, student), their children, and the token's own name, access and expiry.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    return [
        'user' => ApiSerialize::user(Api::currentUser()),
        'roles' => Application::rolesForUser($ctx->id),
        'is_developer' => Api::callerIsDeveloper(),
        'children' => ApiSerialize::list(StudentTeacherManagement::childrenOfParent($ctx->id), [ApiSerialize::class, 'person']),
        'token' => ApiSerialize::token(Api::currentToken()),
    ];
});
